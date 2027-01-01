# Report builder

Build your own time reports in Kimai, save them and share them with other users.

A report is a saved definition: which time entries (period, customers, projects, activities, users, teams,
tags, billable, exported), how they are grouped (up to four nested levels) and what is shown (revenue, internal
costs, profit, the individual entries, a chart). The data is calculated every time the report is opened.

![A report with chart, grouped by customer and project](screenshots/view.webp)

| Grouped by month and billable | Individual time entries | Report settings | List of reports |
|---|---|---|---|
| ![Report grouped by month](screenshots/months.webp) | ![Report listing the time entries of a week](screenshots/entries.webp) | ![Settings of a report](screenshots/edit.webp) | ![List of saved reports](screenshots/list.webp) |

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

## Requirements

- Kimai 2.78.0 or newer
- No other plugin is needed

## Installation

Download the [latest release](https://github.com/kitzler-walli/KimaiReportBuilder/releases) and extract it, or
clone the repository, so that the plugin ends up in `var/plugins/ReportBuilderBundle/` (the folder must have
exactly this name):

```
cd var/plugins/
git clone https://github.com/kitzler-walli/KimaiReportBuilder.git ReportBuilderBundle
```

Then rebuild the cache and create the two database tables of the plugin:

```
bin/console kimai:reload --env=prod
bin/console kimai:bundle:report-builder:install
```

The reports are found under *Reporting › Custom reports*. All roles may open and create reports by default;
this can be changed on the roles screen, in the block "Custom reports".

## Updating

Replace the folder `var/plugins/ReportBuilderBundle/` with the new version (or `git pull`) and run the two
commands from the installation again.

## Notes

- On the report page the arrows next to the period step back and forth: a month for monthly periods, a week
  for weekly ones, a quarter or year accordingly, and the own length for fixed dates. The saved report is not
  changed, and the exports use the period that is shown.
- Running time entries (without end) are not included.
- The tag filter selects entries that have at least one of the chosen tags.
- Custom fields of time entries (for example from the "Custom fields" plugin) can be used as filters. They show up
  in the report settings automatically: yes-no fields as "All / Yes / No", all other fields as a text the value
  has to contain. "No" also matches entries where the field was never filled in. Fields that are hidden, or that
  only exist for single customers, projects or activities, are not offered.
- When grouping by tag, an entry with several tags is counted under each of its tags. Levels above the tag
  level and the grand total count every entry once, so the tag groups can add up to more than the total.
- Groups are sorted by name (days, weeks, months and years by date), by duration or by revenue, ascending or
  descending. The sorting applies to every grouping level, and also to the chart and the exports. Sorting by
  revenue is only applied for people who may see rates.
- Rounding rounds every entry up to the chosen number of minutes. Only the duration is rounded, revenue and
  costs stay as recorded.
- At most 2000 individual entries are listed; above that only the groups and totals are shown.
- Exports: XLSX, CSV (semicolon separated, decimal separator of the user's language) and PDF.
- A period is a range of calendar days. An entry belongs to the day it was recorded on, in the timezone it was
  recorded in, as in Kimai's own reports. Only "today" depends on the timezone of the person looking at the report.

## Tests

The plugin has its own test suite. It needs a Kimai installation with the development dependencies
(`composer install`) and a test database, configured as for the tests of Kimai itself. From the Kimai root:

```
vendor/bin/phpunit -c var/plugins/ReportBuilderBundle/phpunit.xml.dist
vendor/bin/phpstan analyse -c var/plugins/ReportBuilderBundle/phpstan.neon var/plugins/ReportBuilderBundle
vendor/bin/php-cs-fixer fix --config var/plugins/ReportBuilderBundle/.php-cs-fixer.dist.php
```

The test run drops and re-creates the database named in `DATABASE_URL`, so never point it at real data.
Kimai does not load plugins in its test environment; the suite therefore boots `Tests/TestKernel.php`, which
is Kimai plus this plugin. `Tests/Scenario.php` describes the time entries all expected numbers are based on.

## Support

Please report bugs and ideas in the [issue tracker](https://github.com/kitzler-walli/KimaiReportBuilder/issues).
Contact: Stephan Kitzler-Walli, KW software solutions GmbH, <stephan.kitzler-walli@kw.at>

## License

MIT, see [LICENSE](LICENSE).
