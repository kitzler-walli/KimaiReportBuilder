# Report builder

Build your own time reports in Kimai, save them and share them with other users.

A report is a saved definition: which time entries (period, customers, projects, activities, users, teams,
tags, billable, exported), how they are grouped (up to four nested levels) and what is shown (revenue, internal
costs, profit, the individual entries, a chart). The data is calculated every time the report is opened.

## Who sees what

- Sharing a report (with selected teams or all users) shares the **definition** only.
- The **data** always follows the permissions of the person looking at it: the time entries are read through
  Kimai's own timesheet query, so team restrictions on customers, projects and activities apply as in the
  timesheet lists. Without `view_other_timesheet` a user only gets his own entries; a teamlead additionally
  gets the members of his teams.
- Revenue, costs and profit need `view_rate_other_timesheet` (or `view_rate_own_timesheet` for users who only
  see their own entries). Otherwise the columns are left out and a notice is shown.

## Permissions

| Permission | Meaning | Default roles |
|---|---|---|
| `view_custom_report` | open own reports and reports shared with you | all |
| `create_custom_report` | create, edit, duplicate and delete own reports | all |
| `manage_custom_report` | see, edit and delete the reports of every user | super admin |

## Installation

Copy the folder to `var/plugins/ReportBuilderBundle`, then run:

```
bin/console kimai:reload
bin/console kimai:bundle:report-builder:install
```

The reports are found under *Reporting › Custom reports*.

## Notes

- On the report page the arrows next to the period step back and forth: a month for monthly periods, a week
  for weekly ones, a quarter or year accordingly, and the own length for fixed dates. The saved report is not
  changed, and the exports use the period that is shown.
- Running time entries (without end) are not included.
- The tag filter selects entries that have at least one of the chosen tags.
- When grouping by tag, an entry with several tags is counted under each of its tags. Levels above the tag
  level and the grand total count every entry once, so the tag groups can add up to more than the total.
- Rounding rounds every entry up to the chosen number of minutes. Only the duration is rounded, revenue and
  costs stay as recorded.
- At most 2000 individual entries are listed; above that only the groups and totals are shown.
- Exports: XLSX, CSV (semicolon separated, decimal separator of the user's language) and PDF.
