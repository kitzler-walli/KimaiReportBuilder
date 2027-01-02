# Changelog

## 1.2.1

- Fixed dates: the begin and end of a report could not be entered in the report settings. The fields now use the
  date picker of Kimai with the date format of the user.

## 1.2.0

- Sort the groups by name or date, duration or revenue, ascending or descending. The sorting applies to every
  grouping level, the chart and the exports.

## 1.1.0

- Filter by custom fields of time entries: yes-no fields with "All / Yes / No", other fields by a text they contain

## 1.0.1

- Periods select time entries by the day they were recorded on, as Kimai's own reports do. Before, the period was
  taken in the timezone of the viewer, so entries recorded in another timezone could appear under a day, week or
  month outside the period.
- Listed entries are sorted by day and the start time that is shown

## 1.0.0

Compatible with Kimai 2.78.0 and newer.

- Saved reports with filters for period, customers, projects, activities, users, teams, tags, billable and exported
- Up to four nested grouping levels: customer, project, activity, user, tag, day, week, month, year, billable, exported
- Optional revenue, internal costs and profit, list of the individual time entries, rounding, bar or pie chart
- Step back and forth through periods without changing the saved report
- Exports as XLSX, CSV and PDF
- Private reports, reports shared with teams or with all users; the data always follows the permissions of the viewer
- English and German
