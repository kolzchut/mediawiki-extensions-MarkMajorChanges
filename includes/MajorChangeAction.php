<?php

namespace MediaWiki\Extension\MarkMajorChanges;

use Article;
use CargoSQLQuery;
use ChangeTags;
use ErrorPageError;
use FormAction;
use InvalidArgumentException;
use ManualLogEntry;
use MediaWiki\Config\Config;
use MediaWiki\Context\IContextSource;
use MediaWiki\Html\Html;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Language\Language;
use MediaWiki\Languages\LanguageNameUtils;
use MediaWiki\Message\Message;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\User\User;
use MWException;
use MWExceptionHandler;
use MWHttpRequest;
use PermissionsError;
use UtfNormal\Validator;
use Wikimedia\Message\MessageValue;
use Wikimedia\Rdbms\DBError;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Class MajorChangeAction
 *
 * A lot of this is ripped from SpecialEditTags, which implements the EditTagsAction
 * (which otherwise I could have simply extended, drat)
 */
class MajorChangeAction extends FormAction {
	/** @var array Mapping of Jira custom field names to their IDs */
	protected const FIELD_IDS = [
		'LANGUAGE' => 'customfield_10305',
		'PAGE_TITLE' => 'customfield_10201',
		'LINK' => 'customfield_11689',
		'WIKI_CATEGORIES' => 'customfield_10800',
		'ARTICLE_TRANSLATED_TO' => 'customfield_11711',
		'BENEFITS_ENGINE_ID' => 'customfield_11710',
		'CONTENT_AREA' => 'customfield_11691'
	];

	/** Longest error text shown to the editor, in characters, ellipsis included */
	private const MAX_JIRA_ERROR_LENGTH = 500;

	/** The form of the key Jira gives a new issue, such as "KZ-123" */
	private const CREATED_KEY_PATTERN = '/^[A-Z][A-Z0-9_]{0,254}-[0-9]{1,19}$/D';

	/**
	 * How curl words a connection that was never made: a DNS failure or a refused
	 * connection, to Jira or to a proxy. Core passes on only the text, not the error
	 * number. A wording not listed here counts as unknown, which is the safe side.
	 */
	private const NEVER_CONNECTED_PATTERN =
		"/^(Failed to connect to|Could not connect to|Couldn't connect to|Could not resolve|Couldn't resolve) /i";

	// Constants for issue types
	/** Issue type ID for standalone major change issues (used when no parent ID is provided) */
	private const ISSUE_TYPE_MAJOR_CHANGE = '10009';

	/** Issue type ID for subtasks (used when a parent ID is provided) */
	private const ISSUE_TYPE_SUBTASK = '10001';

	/**
	 * Jira's issue key format: an uppercase project key, a hyphen, the issue number.
	 * The D modifier stops `$` from also matching before a trailing newline.
	 */
	private const JIRA_ISSUE_KEY_PATTERN = '/^[A-Z][A-Z0-9_]*-[0-9]+$/D';

	/** @var string|array|null */
	private $reason;
	/** @var array|null */
	private ?array $langLinks;
	/** @var string|null The parent Jira issue key, validated by onSubmit() */
	private ?string $parentIssueKey = null;

	private Config $config;
	private Language $contentLanguage;
	private LanguageNameUtils $languageNameUtils;
	private PermissionManager $permissionManager;
	private HttpRequestFactory $httpRequestFactory;
	private IConnectionProvider $connectionProvider;
	private RevisionLookup $revisionLookup;

	/**
	 * @param Article $article
	 * @param IContextSource $context
	 * @param Config $config
	 * @param Language $contentLanguage
	 * @param LanguageNameUtils $languageNameUtils
	 * @param PermissionManager $permissionManager
	 * @param HttpRequestFactory $httpRequestFactory
	 * @param IConnectionProvider $connectionProvider
	 * @param RevisionLookup $revisionLookup
	 */
	public function __construct(
		Article $article,
		IContextSource $context,
		Config $config,
		Language $contentLanguage,
		LanguageNameUtils $languageNameUtils,
		PermissionManager $permissionManager,
		HttpRequestFactory $httpRequestFactory,
		IConnectionProvider $connectionProvider,
		RevisionLookup $revisionLookup
	) {
		parent::__construct( $article, $context );
		$this->config = $config;
		$this->contentLanguage = $contentLanguage;
		$this->languageNameUtils = $languageNameUtils;
		$this->permissionManager = $permissionManager;
		$this->httpRequestFactory = $httpRequestFactory;
		$this->connectionProvider = $connectionProvider;
		$this->revisionLookup = $revisionLookup;
	}

	/**
	 * Creates Jira issue(s) based on whether a parent issue ID is provided
	 *
	 * If a parent ID is provided:
	 *   - Creates a single subtask under that parent using wiki's content language
	 * If no parent ID is provided:
	 *   - For pages in exempt namespaces: Creates standalone major change issues for all configured languages
	 *   - For other pages: Creates standalone major change issues for each allowed language link
	 *
	 * @param string|null $parentIssueId Parent issue ID if creating a subtask
	 * @return array|null Array of created issue keys or error messages, keyed by language code,
	 *  or null when Jira is not configured and no issue was attempted
	 */
	protected function createJiraIssues( ?string $parentIssueId ): ?array {
		if ( !$this->isJiraConfigured() ) {
			return null;
		}

		$results = [];
		$allowedLanguages = $this->config->get( 'MarkMajorChangesLanguages' );

		if ( $parentIssueId ) {
			// Create a subtask under the specified parent issue using content language
			$langCode = $this->contentLanguage->getCode();
			$results[$langCode] = $this->createJiraIssue( $parentIssueId, $langCode );
		} elseif ( $this->isNamespaceExemptFromLangLinks() ) {
			// For exempt namespaces, always create issues for all allowed languages
			// regardless of whether the page has language links
			foreach ( array_unique( $allowedLanguages ) as $langCode ) {
				$results[$langCode] = $this->createJiraIssue( null, $langCode );
			}
		} else {
			// For non-exempt namespaces, create issues only for existing allowed language links
			$pageLangLinks = $this->getPageLankLinks();

			foreach ( $pageLangLinks as $langCode => $title ) {
				$results[$langCode] = $this->createJiraIssue( null, $langCode );
			}
		}

		return $results;
	}

	/**
	 * Create one Jira issue. Only createJiraIssues() calls this, and it has already
	 * checked that Jira is configured.
	 *
	 * @param string|null $parentIssueId If provided, creates a subtask linked to this parent
	 * @param string $langCode Language code for setting the language field
	 * @return array The created issue's key, or an error message. See
	 *  handleJiraResponse() for what each status means
	 */
	private function createJiraIssue( ?string $parentIssueId, string $langCode ): array {
		$request = $this->getJiraApiRequestCreateIssue( $parentIssueId, $langCode );
		$status = $request->execute();
		return $this->handleJiraResponse( $status, $request );
	}

	/**
	 * @param Status $status
	 * @param MWHttpRequest $request
	 * @return array The status is one of:
	 *  - 'success': Jira gave the new issue's key
	 *  - 'error': the request was refused or never reached Jira, so no issue was created
	 *  - 'unknown': no definite answer came back, so the issue may exist
	 */
	protected function handleJiraResponse( $status, $request ): array {
		if ( count( $status->getErrors() ) > 0 ) {
			return [
				'status' => $this->isDefiniteJiraFailure( $status, $request ) ? 'error' : 'unknown',
				'message' => $this->getJiraFailureText( $status, $request )
			];
		}
		// A success status can still carry a body that is not Jira's answer, such
		// as a proxy's error page or an empty redirect, so the key is checked. Jira
		// may still have created the issue, so this is not reported as a failure.
		$response = json_decode( $request->getContent() );
		if ( !is_object( $response ) || !isset( $response->key ) || !is_string( $response->key )
			|| !preg_match( self::CREATED_KEY_PATTERN, $response->key )
		) {
			return [
				'status' => 'unknown',
				'message' => $this->msg( 'markmajorchanges-jira-unreadable-response' )->text()
			];
		}
		return [
			'status' => 'success',
			'key' => $response->key
		];
	}

	/**
	 * Whether it is certain that a failed create request created no issue. When in
	 * doubt the answer is no: an editor who is told "not created" tries again, and
	 * that makes a duplicate if Jira had already acted on the request.
	 *
	 * @param Status $status A status with at least one error
	 * @param MWHttpRequest $request
	 * @return bool
	 */
	private function isDefiniteJiraFailure( Status $status, MWHttpRequest $request ): bool {
		// The first error names the cause; see getJiraFailureText()
		$cause = MessageValue::newFromSpecifier( $status->getMessages()[0] );
		if ( $cause->getKey() === 'http-invalid-url' ) {
			// Core refuses such a URL without sending anything
			return true;
		}
		if ( $cause->getKey() === 'http-curl-error' ) {
			$curlError = (string)$cause->getParams()[0]->getValue();
			return (bool)preg_match( self::NEVER_CONNECTED_PATTERN, $curlError );
		}
		// Only a 4xx says the request was refused. A 502 or 504 is a proxy that lost
		// Jira's answer. A 503 can be that too, and a 500 can come from a step that
		// runs after Jira saved the issue. A timeout has no HTTP status, so it is 0.
		$httpStatus = $request->getStatus();
		return $httpStatus >= 400 && $httpStatus < 500;
	}

	/**
	 * What to tell the editor about a failed Jira request: Jira's own answer, or the
	 * request's error when there is no answer, as after a timeout.
	 *
	 * @param Status $status A status with at least one error
	 * @param MWHttpRequest $request
	 * @return string Untrusted plain text, never empty and at most
	 *  MAX_JIRA_ERROR_LENGTH characters long
	 */
	private function getJiraFailureText( Status $status, MWHttpRequest $request ): string {
		// Escaping a body that is not valid UTF-8 would leave an empty string
		$text = trim( Validator::cleanUp( $request->getContent() ) );
		if ( $text === '' ) {
			// A failed connection gives two errors, and only the first names the
			// cause: the second is a generic "0 Error". Not text(), which would
			// expand any wikitext in a reason phrase sent by the server.
			$text = trim( $this->msg( $status->getMessages()[0] )->plain() );
		}
		return $this->getLanguage()->truncateForVisual( $text, self::MAX_JIRA_ERROR_LENGTH );
	}

	/**
	 * Creates the fields for a Jira issue
	 *
	 * @param string|null $parentIssueId If provided, creates a subtask linked to this parent
	 * @param string|null $langCode Language code for setting the language field
	 * @return array Jira issue fields
	 */
	private function getJiraCreateIssueFields( ?string $parentIssueId = null, ?string $langCode = null ): array {
		$jiraConf = $this->config->get( 'MarkMajorChangesJiraConf' );

		$fields = [
			'project' => [
				'key' => $jiraConf['project'],
			],
			'summary' => $this->getTitle()->getFullText(),
			'description' => $this->reason,
			'issuetype' => [
				'id' => $parentIssueId ? self::ISSUE_TYPE_SUBTASK : self::ISSUE_TYPE_MAJOR_CHANGE
			],
			self::FIELD_IDS['PAGE_TITLE'] => $this->getTitle()->getFullText(),
			self::FIELD_IDS['LINK'] => $this->getShortUrl(),
			self::FIELD_IDS['WIKI_CATEGORIES'] => $this->getPageCategories(),
			self::FIELD_IDS['ARTICLE_TRANSLATED_TO'] => $this->getTranslationLanguagesForJira(),
			self::FIELD_IDS['BENEFITS_ENGINE_ID'] => $this->getBenefitsEngineId()
		];

		// Only set the reporter if the current user maps to a Jira account;
		// sending a null id would be rejected by Jira.
		$reporterId = $this->lookupCurrentUserJiraAccountId();
		if ( $reporterId ) {
			$fields['reporter'] = [ 'id' => $reporterId ];
		}

		// Set language field based on language code
		if ( $langCode ) {
			$languageName = $this->languageNameUtils->getLanguageName( $langCode, 'en' );
			if ( $languageName ) {
				$fields[self::FIELD_IDS['LANGUAGE']] = [ 'value' => $languageName ];
			}
		}

		if ( ExtensionRegistry::getInstance()->isLoaded( 'ArticleContentArea' ) ) {
			$contentArea = \MediaWiki\Extension\ArticleContentArea\ArticleContentArea::getArticleContentArea(
				$this->getTitle()
			);
			$fields[self::FIELD_IDS['CONTENT_AREA']] = $contentArea;
		}

		if ( $parentIssueId ) {
			$fields['parent'] = [ 'key' => $parentIssueId ];
		}

		return [ 'fields' => $fields ];
	}

	/** @inheritDoc */
	protected function getFormFields(): array {
		$fields = [];
		$fields['jira_issue_id'] = [
			'type' => 'text',
			'label-message' => 'markmajorchanges-field-jira-issue'
		];
		$fields['reason'] = [
			'type' => 'multiselect',
			'label-message' => 'markmajorchanges-field-reason',
			'options' => $this->getReasonOptionsArray(),
		];

		$fields['reason-other'] = [
			'type' => 'textarea',
			'label-message' => 'markmajorchanges-field-reason-other',
			'maxlength' => '200',
			'size' => 60,
			'rows' => 2,
		];

		return $fields;
	}

	/**
	 * @return array
	 */
	private function getReasonOptionsArray(): array {
		$reasonsArray = [];

		// Add the "other" option
		// $other = $this->msg( 'markmajorchanges-field-reason-options-other' )->text();
		// $reasonsArray[ $other ] = $other;

		// Now add the rest from the system message
		$reasons = explode( "\n", $this->msg( 'markmajorchanges-field-reason-options' )->text() );
		foreach ( $reasons as $value ) {
			$reasonsArray[ $value ] = $value;
		}

		return $reasonsArray;
	}

	/**
	 * The HTMLForm class takes care of basic validation, such as required fields not being empty...
	 *
	 * @param array $data
	 *
	 * @return bool|Status
	 */
	public function onSubmit( $data ) {
		// Save for later
		$this->reason = $this->getRequest()->getArray( 'wpreason' );
		$this->reason[] = $this->getRequest()->getText( 'wpreason-other' );
		$this->reason = implode( "\n", $this->reason );
		$this->reason = trim( $this->reason );

		// Make sure we got a reason from one of the above fields
		if ( empty( $this->reason ) ) {
			return Status::newFatal( 'markmajorchanges-field-reason-required' );
		}

		// Check if the reported JIRA issue actually exists. Jira project keys are
		// always uppercase, so a lowercase entry is normalised rather than refused.
		$jiraIssueId = strtoupper( trim( (string)( $data['jira_issue_id'] ?? '' ) ) );
		if ( $jiraIssueId !== '' ) {
			// The key goes into the path of an authenticated Jira API request, so
			// anything but a well-formed key is refused before any request is made.
			if ( !self::isValidJiraIssueKey( $jiraIssueId ) ) {
				return Status::newFatal(
					'markmajorchanges-jira-parent-issue-doesnt-exist',
					Message::plaintextParam( $jiraIssueId )
				);
			}
			$parentStatus = $this->checkParentIssue( $jiraIssueId );
			if ( !$parentStatus->isGood() ) {
				return $parentStatus;
			}
			$this->parentIssueKey = $jiraIssueId;
		}

		return true;
	}

	/**
	 * @throws PermissionsError
	 * @throws ErrorPageError
	 */
	public function show() {
		// Check if language links are required for this namespace
		if ( !$this->isNamespaceExemptFromLangLinks() && !$this->hasLangLinks() ) {
			throw new ErrorPageError(
				'markmajorchanges-not-translated-error', 'markmajorchanges-not-translated-error'
			);
		}

		// Use jQuery.plugin.byteLimit to limit "reason" according to DB column (255B)
		$this->getOutput()->addModules( 'mediawiki.action.majorchange' );

		parent::show();
	}

	/**
	 * Users need both 'markmajorchanges' & 'changetags' permissions, but getRestriction() only
	 * allows to check one permission, so we do another check here
	 *
	 * @param User $user
	 *
	 * @return void
	 * @throws PermissionsError
	 * @throws \ReadOnlyError
	 * @throws \UserBlockedError
	 */
	protected function checkCanExecute( User $user ) {
		$errors = $this->permissionManager->getPermissionErrors( 'changetags', $this->getUser(), $this->getTitle() );
		if ( count( $errors ) ) {
			throw new PermissionsError( 'changetags', $errors );
		}

		parent::checkCanExecute( $user );
	}

	/**
	 * @inheritDoc
	 * @throws MWException
	 */
	public function onSuccess() {
		// The ticket is null if something else in this request wrote to the database first.
		// Core then refuses the early commit and logs that, and it all waits for the end.
		$ticket = $this->connectionProvider->getEmptyTransactionTicket( __METHOD__ );
		try {
			$saved = $this->saveTags();
			// A Jira issue cannot be taken back, so commit before the first one. This also
			// keeps the tag from being locked while Jira answers.
			$this->connectionProvider->commitAndWaitForReplication( __METHOD__, $ticket );
		} catch ( DBError $e ) {
			// Drop the whole transaction, not only what saveTags() did: after a deadlock
			// or a lost connection the database has done that already. Nothing is saved
			// then, so no Jira issue is created and the form can be sent again.
			MWExceptionHandler::rollbackPrimaryChangesAndLog( $e );
			$this->getOutput()->addHTML( Html::errorBox(
				$this->msg( 'markmajorchanges-tag-not-saved' )->escaped()
			) );
			$this->getOutput()->addReturnTo( $this->getTitle() );
			return;
		}
		if ( $saved ) {
			$this->getOutput()->setPageTitleMsg( $this->msg( 'actioncomplete' ) );
			$this->getOutput()->addHTML( Html::successBox( $this->msg( 'tags-edit-success' )->escaped() ) );
		} else {
			// The Jira issues below are still created: they carry the new reason
			$this->getOutput()->addHTML( Html::warningBox(
				$this->msg( 'markmajorchanges-already-marked' )->escaped()
			) );
		}

		// Use the key onSubmit() validated, not the raw request value
		$results = $this->createJiraIssues( $this->parentIssueKey );
		if ( $results === null ) {
			// The revision is tagged, but no Jira issue was even attempted
			$this->getOutput()->addHTML( Html::warningBox(
				$this->msg( 'markmajorchanges-jira-not-configured' )->escaped()
			) );
		}

		// Show a box for every issue. The revision is tagged, but a Jira issue may
		// not have been created — surface that in a box rather than plain text so the
		// editor is not misled by the success page.
		foreach ( $results ?? [] as $langCode => $result ) {
			// The message may be Jira's raw error body, which is untrusted upstream
			// text, so it is shown as it came rather than parsed as wikitext
			if ( $result['status'] === 'error' ) {
				$this->getOutput()->addHTML( Html::errorBox(
					$this->msg( 'markmajorchanges-jira-error' )
						->plaintextParams( $result['message'], $langCode )->parse()
				) );
			} elseif ( $result['status'] === 'unknown' ) {
				// Jira may have created the issue, so the wrapper claims no failure
				$this->getOutput()->addHTML( Html::warningBox(
					$this->msg( 'markmajorchanges-jira-result-unknown' )
						->plaintextParams( $result['message'], $langCode )->parse()
				) );
			} else {
				// Not a link: the configured URL can be Atlassian's API gateway, which
				// has no page for an issue
				$this->getOutput()->addHTML( Html::successBox(
					$this->msg( 'markmajorchanges-jira-created' )
						->plaintextParams( $result['key'], $langCode )->parse()
				) );
			}
		}

		// The form always creates an issue for every language, so sending it again for
		// the ones that are missing would duplicate the rest
		$statuses = array_unique( array_column( $results ?? [], 'status' ) );
		if ( count( $statuses ) > 1 && in_array( 'success', $statuses ) ) {
			$this->getOutput()->addHTML( Html::warningBox(
				$this->msg( 'markmajorchanges-jira-partly-created' )->escaped()
			) );
		}

		$this->getOutput()->addReturnTo( $this->getTitle() );
	}

	/**
	 * @param MWHttpRequest $request
	 *
	 * @return mixed
	 */
	private function getResponseContent( MWHttpRequest $request ) {
		return json_decode( $request->getContent() );
	}

	/**
	 * Creates a request object for creating a Jira issue
	 *
	 * @param string|null $parentIssueId If provided, creates a subtask linked to this parent
	 * @param string|null $langCode Language code for setting the language field
	 * @return MWHttpRequest|null Null when Jira is not configured
	 */
	protected function getJiraApiRequestCreateIssue(
		?string $parentIssueId = null, ?string $langCode = null ): ?MWHttpRequest {
		return $this->getJiraApiRequest( 'issue', $this->getJiraCreateIssueFields( $parentIssueId, $langCode ) );
	}

	/**
	 * Whether a string is a well-formed Jira issue key, such as "KZ-123"
	 *
	 * @param string $key
	 * @return bool
	 */
	public static function isValidJiraIssueKey( string $key ): bool {
		return preg_match( self::JIRA_ISSUE_KEY_PATTERN, $key ) === 1;
	}

	/**
	 * @param string $issueKey
	 *
	 * @return MWHttpRequest|null A request that was not sent yet, or null when Jira is
	 *  not configured
	 * @throws InvalidArgumentException If $issueKey is not a well-formed Jira issue key
	 */
	private function getJiraIssueRequest( string $issueKey ): ?MWHttpRequest {
		// A key holding '/', '?' or '..' would reach another endpoint of the Jira API
		if ( !self::isValidJiraIssueKey( $issueKey ) ) {
			throw new InvalidArgumentException( 'Not a valid Jira issue key' );
		}
		return $this->getJiraApiRequest( 'issue/' . rawurlencode( $issueKey ) );
	}

	/**
	 * Ask Jira whether an issue can be the parent of a new one.
	 *
	 * Only a 404 says that the issue does not exist. Every other failure, such as a
	 * timeout, a proxy's error or refused credentials, says nothing about the issue. It
	 * still stops the form: nothing is saved yet, so the editor can send it again. If the
	 * form went on, the change would be marked, and the Jira issue would most likely fail.
	 *
	 * @param string $issueKey
	 *
	 * @return Status Good when the issue exists and is open. An issue whose fields carry
	 *  no resolution counts as open.
	 * @throws InvalidArgumentException If $issueKey is not a well-formed Jira issue key
	 */
	private function checkParentIssue( string $issueKey ): Status {
		$request = $this->getJiraIssueRequest( $issueKey );
		if ( !$request ) {
			// The parent issue cannot be checked, so it is refused rather than trusted
			return Status::newFatal( 'markmajorchanges-jira-not-configured' );
		}
		$status = $request->execute();
		if ( $request->getStatus() === 404 ) {
			return Status::newFatal( 'markmajorchanges-jira-parent-issue-doesnt-exist', $issueKey );
		}
		if ( !$status->isGood() ) {
			return $this->newParentIssueUncheckedStatus( $issueKey, $this->getJiraFailureText( $status, $request ) );
		}
		// A success status alone is not enough: a proxy's error page or a login
		// redirect also has one, and cannot confirm that the issue exists
		$fields = $this->getJiraIssueFields( $request );
		if ( $fields === null ) {
			return $this->newParentIssueUncheckedStatus(
				$issueKey, $this->msg( 'markmajorchanges-jira-unreadable-response' )->text()
			);
		}
		if ( ( $fields->resolution ?? null ) !== null ) {
			return Status::newFatal( 'markmajorchanges-jira-parent-issue-is-closed', $issueKey );
		}
		return Status::newGood();
	}

	/**
	 * @param string $issueKey
	 * @param string $cause Untrusted plain text
	 * @return Status
	 */
	private function newParentIssueUncheckedStatus( string $issueKey, string $cause ): Status {
		return Status::newFatal(
			'markmajorchanges-jira-parent-issue-unchecked',
			$issueKey,
			// The cause can be Jira's raw body, so it is not parsed as wikitext
			Message::plaintextParam( $cause )
		);
	}

	/**
	 * @param MWHttpRequest $request An executed issue request
	 *
	 * @return \stdClass|null The issue's fields, or null when the body is not a Jira issue
	 */
	private function getJiraIssueFields( MWHttpRequest $request ): ?\stdClass {
		$issue = json_decode( $request->getContent() );
		if ( !is_object( $issue ) || !isset( $issue->fields ) || !is_object( $issue->fields ) ) {
			return null;
		}
		return $issue->fields;
	}

	/**
	 * Whether Jira has a URL and credentials to use. The site sets an unset value to
	 * an empty string, not null, so an empty or blank value counts as not configured.
	 *
	 * @return bool
	 */
	private function isJiraConfigured(): bool {
		$jiraConf = $this->config->get( 'MarkMajorChangesJiraConf' );
		if ( !is_array( $jiraConf ) ) {
			return false;
		}
		foreach ( [ 'url', 'username', 'password' ] as $key ) {
			$value = $jiraConf[$key] ?? null;
			if ( !is_string( $value ) || trim( $value ) === '' ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param string $urlPath
	 * @param array $postData
	 *
	 * @return MWHttpRequest|null Null when Jira is not configured
	 */
	private function getJiraApiRequest( string $urlPath, array $postData = [] ): ?MWHttpRequest {
		$request = null;
		$jiraConf = $this->config->get( 'MarkMajorChangesJiraConf' );
		if ( $this->isJiraConfigured() ) {
			$request = $this->httpRequestFactory->create( $jiraConf['url'] . '/rest/api/2/' . $urlPath, [
				'method' => empty( $postData ) ? 'GET' : 'POST',
				'username' => $jiraConf['username'],
				'password' => $jiraConf['password'],
				'postData' => json_encode( $postData )
			] );
			$request->setHeader( 'Content-Type', 'application/json' );
			$request->setHeader( 'Accept', 'application/json' );
		}

		return $request;
	}

	/**
	 * @return array
	 */
	private function getTranslationLanguagesForJira(): array {
		// To update a multi-select field by value and not id, we have to pass an
		// object with specific 'value' => $value
		$translations = [];
		foreach ( $this->getPageLankLinks() as $key => $val ) {
			$translations[] = [ 'value' => $key ];
		}

		return $translations;
	}

	/**
	 * @return string
	 */
	private function getCurrentContentLanguageName(): string {
		return $this->languageNameUtils->getLanguageName( $this->contentLanguage->getCode(), 'en' );
	}

	/**
	 * Find the Jira account that matches the current user's email address.
	 *
	 * Only a confirmed address is used: an unconfirmed one proves nothing about
	 * who owns it, and the account found becomes the Jira issue's reporter.
	 *
	 * @return string|null Jira user's account ID
	 */
	private function lookupCurrentUserJiraAccountId(): ?string {
		$user = $this->getUser();
		if ( !$user->isEmailConfirmed() ) {
			return null;
		}
		$email = $user->getEmail();
		$accountId = null;
		if ( $email !== '' ) {
			$request = $this->getJiraApiRequest( 'user/search?query=' . rawurlencode( $email ) );
			if ( !$request ) {
				return null;
			}
			$request->execute();
			$content = $this->getResponseContent( $request );
			if ( is_array( $content ) && isset( $content[0]->accountId ) ) {
				$accountId = $content[0]->accountId;
			}
		}

		return $accountId;
	}

	/**
	 * @return bool
	 */
	protected function hasLangLinks(): bool {
		return !empty( $this->getPageLankLinks() );
	}

	/**
	 * @return string|null a short URL for Jira's tiny URL field, or null when no
	 *  shortlinkFormat is configured
	 */
	private function getShortUrl(): ?string {
		$jiraConf = $this->config->get( 'MarkMajorChangesJiraConf' );
		// The key is optional: a config without it gets no short URL, not a warning
		$shortlinkFormat = $jiraConf['shortlinkFormat'] ?? null;
		if ( !is_string( $shortlinkFormat ) || $shortlinkFormat === '' ) {
			return null;
		}
		$articleId = $this->getTitle()->getArticleID();
		$lang = $this->getLanguage()->getHtmlCode();

		return str_replace( [ '$articleId', '$lang' ], [ $articleId, $lang ], $shortlinkFormat );
	}

	/**
	 * @return array
	 */
	private function getPageCategories(): array {
		$categories = array_keys( $this->getTitle()->getParentCategories() );
		$categories = str_replace( $this->getLanguage()->getNsText( NS_CATEGORY ) . ':', '', $categories );

		return $categories;
	}

	/**
	 * Checks if the current namespace is exempt from language links requirement
	 *
	 * @return bool True if the namespace is exempt
	 */
	protected function isNamespaceExemptFromLangLinks(): bool {
		$namespaceId = $this->getTitle()->getNamespace();
		$exemptNamespaces = $this->config->get( 'MarkMajorChangesLangLinksExemptNamespaces' );

		return in_array( $namespaceId, $exemptNamespaces );
	}

	/**
	 * Get an array of existing interlanguage links, with the language code in the key and the
	 * title in the value.
	 *
	 * Taken from Core's LinksUpdate::getExistingInterlangs() [includes/deferred/LinksUpdate.php]
	 *
	 * @return array
	 */
	protected function getPageLankLinks(): array {
		if ( isset( $this->langLinks ) ) {
			return $this->langLinks;
		}

		$allowedLanguages = $this->config->get( 'MarkMajorChangesLanguages' );

		$dbr = $this->connectionProvider->getReplicaDatabase();
		$res = $dbr->select(
			'langlinks', [ 'll_lang', 'll_title' ],
			[ 'll_from' => $this->getTitle()->getArticleID() ], __METHOD__
		);
		$arr = [];
		foreach ( $res as $row ) {
			if ( in_array( $row->ll_lang, $allowedLanguages ) ) {
				$arr[$row->ll_lang] = $row->ll_title;
			}
		}

		$this->langLinks = $arr;
		return $arr;
	}

	/**
	 * Get the Government Benefit Engine ID saved by Extension:Cargo on the wiki
	 *
	 * @return null|string
	 */
	private function getBenefitsEngineId() {
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'Cargo' ) ) {
			return null;
		}
		try {
			$cargoQuery = CargoSQLQuery::newFromValues(
				'page_metadata',
				'benefits_engine_id=id',
				'_pageID = ' . $this->getTitle()->getArticleID(),
				null, null, null, null, '1', null
			);
			$result = $cargoQuery->run();
			return empty( $result ) ? null : $result[0]['id'];
		} catch ( MWException $e ) {
			MWExceptionHandler::logException( $e );
			return null;
		}
	}

	/**
	 * @see Copied from ChangeTags::updateTagsWithChecks()
	 *
	 * @param array|null $tags Tags to add to the change
	 * @param int|null $rev_id The rev_id of the change to add the tags to
	 * @param User|null $user Tagging user
	 * @param string $reason Comment for the log
	 *
	 * @return void
	 * @throws MWException
	 */
	protected function logTagAdded( ?array $tags, ?int $rev_id, ?User $user, string $reason ) {
		// log it
		$logEntry = new ManualLogEntry( 'tag', 'update' );
		$logEntry->setPerformer( $user );
		$logEntry->setComment( $reason );

		// find the appropriate target page
		if ( $rev_id ) {
			$rev = $this->revisionLookup->getRevisionById( $rev_id );
			if ( $rev ) {
				$logEntry->setTarget( $rev->getPageAsLinkTarget() );
			}
		}

		if ( !$logEntry->getTarget() ) {
			// target is required, so we have to set something
			$logEntry->setTarget( SpecialPage::getTitleFor( 'Tags' ) );
		}

		// Write the full tag/update parameter set (including the empty
		// "removed" pair) so the entries stay well-formed for core
		// TagLogFormatter, which reads 9:number:tagsRemovedCount. Omitting
		// them triggers an "undefined array key" warning wherever core
		// formats the entry (e.g. Special:Log). See #7.
		$logParams = [
			'4::revid' => $rev_id,
			'6:list:tagsAdded' => $tags,
			'7:number:tagsAddedCount' => count( $tags ),
			'8:list:tagsRemoved' => [],
			'9:number:tagsRemovedCount' => 0,
		];
		$logEntry->setParameters( $logParams );
		$logEntry->setRelations( [ 'Tag' => $tags ] );

		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$logId = $logEntry->insert( $dbw );

		// Only send this to UDP, not RC, similar to patrol events
		$logEntry->publish( $logId, 'udp' );
	}

	/**
	 * Tag the latest revision and log it with the reason
	 *
	 * @return bool False when the revision already had the tag, so nothing was saved
	 * @throws DBError The caller must then roll back the transaction, which can hold
	 *  the tag without its log entry
	 * @throws MWException
	 */
	protected function saveTags(): bool {
		$revId = $this->getTitle()->getLatestRevID();
		$reason = $this->reason;
		$user = $this->getUser();

		$tags[] = MarkMajorChanges::getMainTagName();

		// Should we use DeferredUpdates::addCallableUpdate?
		if ( !ChangeTags::addTags( $tags, null, $revId ) ) {
			return false;
		}
		$this->logTagAdded( $tags, $revId, $user, $reason );
		return true;
	}

	/** @inheritDoc */
	public function getName(): string {
		return 'markmajorchange';
	}

	/**
	 * We don't want a subtitle text here
	 *
	 * @inheritDoc
	 */
	protected function getDescription(): string {
		return '';
	}

	/** @inheritDoc */
	protected function getPageTitle() {
		// Return a Message, not a string: a string return from
		// Action::getPageTitle() is deprecated since MediaWiki 1.41.
		return $this->msg( 'markmajorchange-action-title' )->params( parent::getPageTitle() );
	}

	/** @inheritDoc */
	public function getRestriction(): string {
		return 'markmajorchange';
	}

	/** @inheritDoc */
	protected function preText(): string {
		return $this->msg( 'markmajorchange-form-desc' )->text();
	}

	/**
	 * @return true
	 */
	protected function usesOOUI(): bool {
		return true;
	}

	// @todo get existing change tags so no one tries to resubmit
	/*
	private function getExistingChangeTags() {
		// $tags = Revision::
	}
	*/

}
