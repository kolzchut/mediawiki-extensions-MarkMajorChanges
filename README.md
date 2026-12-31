MarkMajorChanges extension for MediaWiki
========================================

NOTE: this is a custom extension for Kol-Zchut (kolzchut.org.il).
      It was not designed with public use in mind.

The extension creates Jira tickets for manually specified "major" changes in wiki pages, to allow our translation team to track them.
It also creates a tag for the change, which can be used to filter the log.

## TODO
- Allow lookup of existing *open* Jira issues... maybe allow filtering by user
- AJAX form?

## Usage
Adds an action to a page to mark as major change. This action is logged. the log can be viewed at
`[[Special:MajorChangesLog]]` by users with the `majorchanges-log` right, which the extension grants
to the `editor` and `staff` groups.

Also adds an API query, majorchangeslogevents, used this way:

```api.php?action=query&format=json&prop=info&list=majorchangeslogevents```

It uses the same parameters as ```logevents```, but sets the action as tag/update and adds a URL.
It needs the `majorchanges-log` right too. A bot password carries that right in its basic grant, if the
account itself has it.

## Configuration
1. `$wgMarkMajorChangesLanguages` - the languages for which major changes will be created in Jira. A site value replaces the default (`ar` and `ru`).
2. `$wgMarkMajorChangesJiraConf` - the configuration for the Jira API. See `extension.json` for details.
3. `$wgMarkMajorChangesLangLinksExemptNamespaces` - array of namespace IDs where pages don't need to have language links for the major change action to be available. In such namespaces, Jira issues will always be created for all languages in `$wgMarkMajorChangesLanguages`, regardless of whether the page has language links.
4. It is possible to edit `[[MediaWiki:markmajorchanges-field-reason-options]]` to change the list
   of common reasons.

## Technical
ChangeTags and SpecialEditTags aren't modular enough, so I was forced to rip parts of each to use here (such as
the logging action).
This extension shows an action form (FormAction) that applies the appropriate tag (majorchange/arabic) and then logs it.

## Changelog
### 0.8.3 [2026-12-31]
- The `majorchangeslogevents` API query no longer drops the results of the other
  modules in the same request. When it finds nothing, it now answers with an empty
  list, as `logevents` does, instead of leaving its key out.
### 0.8.2 [2026-12-28]
- The `majorchangeslogevents` API query now needs the `majorchanges-log` right, as
  `Special:MajorChangesLog` does, and its answers are never publicly cacheable. It
  used to have no check of its own.
### 0.8.1 [2026-12-21]
- `Special:MajorChangesLog` is now for the `editor` and `staff` groups only, as
  `Special:Log` is on Kol-Zchut. The `majorchanges-log` right used to be granted
  to everyone (`*`), and the page never checked it, so anonymous visitors could
  read who marked which change and why.
### 0.8.0 [2026-07-01]
- Modernized for MediaWiki 1.43: instance-based hook handlers with service
  injection, `AutoloadNamespaces`, namespaced classes under
  `MediaWiki\Extension\MarkMajorChanges\`, and PHP files moved to `includes/`.
- Registered the toolbar action on the surviving `SkinTemplateNavigation::Universal`
  hook (the legacy `SkinTemplateNavigation` hook is no longer fired by core, which
  had silently removed the button).
- Fixed the `majorchangeslogevents` API module, which no longer instantiated under
  1.43 (its constructor did not forward the services required by the parent), and
  made its `mode`/`category` parameters tolerate being omitted.
- Converted client scripts from jQuery to vanilla JS; `modules/` renamed to
  `resources/`; added eslint/stylelint config and refreshed dev dependencies.
### 0.7.0 [2025-02-27]
- Added configuration option `MarkMajorChangesLangLinksExemptNamespaces`: allows specifying namespaces where pages don't need language links for the major change action to be available
  - In exempt namespaces to always create Jira issues for all allowed languages, regardless of existing language links
- Fixed language link validation to only consider links in allowed languages
### 0.6.0 [2024-12-24]
- Multilingual support: create a jira issue for each language link in the page
### 0.5.1 [2021-10-27]
- Add a dropdown field to select common reasons. This will be added to the description field in Jira.
### 0.5.0 [2021-10-17]
- Major: push tickets into Atlassian Jira
  - Allow specifying an existing Jira issue number to add as subtask to
  - If no parent jira specified, open as a separate issue.
- Remove the majorchange/arabic distinction

### 0.4.0 [2020-10-28]
- Add "lemode" param to API, to limit by tag (onlyminor, onlymajor, all)
- Add "lecategory" param to API, to limit to a specific category

### 0.3.0 [2020-10-23]
- Add an API query to retrieve the log (based on query/logevents)

### 0.2.0 [2020-10-21]
- Special page updated:
  - Add the option to filter by start/end date
  - Use OOUI for display
  - Use FormOptions and a form descriptor to handle all the fields instead of manually building it

### 0.1.0 [2017-09-07]
- Allow to mark a change as "taken care of" when viewing the log.
  This uses MW's default capability of applying tags to log lines as
  well.
- The log can be filtered by handled/queued changes.
- i18n has taken another hit - the extension is even more
  Kol-Zchut's-specific than ever.

### 0.0.3 [2016-02-29]
- Hide secondary change checkbox on action page if the page doesn't have
  an Arabic language link (Kol-Zchut centric, no way around this for now)
- Automatically mark a change as a secondary change too, if it has a langlink
  and it is being marked as a major change
- New Special:MajorChangesLog, which shows only relevant log entires
  AND allows filtering by the *revision's* tags (special:log only allows
  filtering by the log entry's tags, which is useless for this).

### 0.0.2 [2016-02-17]
Fix permission issues

### 0.0.1 [2016-02-10]
initial version
