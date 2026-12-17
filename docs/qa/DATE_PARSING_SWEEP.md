# Date parsing sweep (#930)

The request gate (`InputGateSubscriber` + `DateBounds`) only checks a date is in range, and "2027-12-32" sorts inside the range, so it got through. PHP then either rolls it over silently or throws:

| Input | `createFromFormat('Y-m-d')` | `new DateTimeImmutable($t)` |
|---|---|---|
| `2027-12-32` | false (a failure; a caller that chains on it is a 500) | throws |
| `2027-02-30` | **Mar 2, no error** (a warning nobody reads) | **Mar 2, no error** |
| `2027-01-05 25:00` (`Y-m-d H:i`) | **Jan 6 01:00, no error** | throws |
| `abc` | false | throws |
| `10000-01-01` | false | **2000-01-01 10:00** |

Every parse of text now goes through `App\Validation\StrictDate` (`parse`, `date`, `dateTime`, `parseLoose`, `isDate`): `createFromFormat` must succeed with no warning and no error, and `format()` back must equal the input (`parse`); `parseLoose` keeps the several formats a free-text box accepted but refuses rollovers, runs of five digits and years outside 1900..9999. A null answer is handled the way the site already handled unreadable input. `DateBounds` (range) and `StrictDate` (is it a date at all) are independent; use both where the range matters.

Gate test: `tests/Validation/StrictDateTest.php` (helper) and `tests/Validation/DateParseSitesTest.php` (sites; red on the unfixed code).

## Changed (before = behaviour on base for `2027-12-32` / `2027-02-30` / `2027-01-05 25:00` / `abc`)

| Site | Value comes from | Before | Now on null |
|---|---|---|---|
| `src/Twig/CalendarDateExtension.php:49` | stored `Y-m-d` strings, shown | Dec 32 shown as Jan 1 2028, Feb 30 as Mar 2; abc echoed | echoed as stored |
| `src/Service/TextInput.php:135` | every typed calendar date (already round-trip checked) | strict | same; now one helper |
| `src/Service/BusinessDate.php:100` (`momentForLocalDate`) | typed date box (already round-trip checked) | null | same; one helper |
| `src/Service/Document/SellSideLineReconciler.php:383` | posted line `restock_eta` | Feb 30 became Mar 2, silently stored; Dec 32 false (blank) | blank ETA |
| `src/Controller/Admin/OrderController.php:2621` | posted line `restock_eta` | same as above | blank ETA |
| `src/Controller/Customer/OrderController.php:337` | customer typed "expected delivery" | Feb 30 shown as "Mar 2"; Dec 32 and abc as typed | shown as typed |
| `src/Controller/Admin/InvoiceController.php:2076` (`calendarDate`) | posted invoice date | Feb 30 stored as Mar 2; others null | null (today / existing date used) |
| `src/Controller/Admin/InvoiceController.php:3135` (`receivedAt`) | posted payment date | Feb 30 recorded as Mar 2; others DomainException | DomainException |
| `src/Controller/Admin/CreditMemoController.php:976` (`postedDate`) | posted dates | same | DomainException |
| `src/Controller/Admin/AbstractAdminController.php:73` (`parseDateFilter`, `calendarDateFilter`) | every list filter box | Dec 32 and Feb 30 rolled (m-d-Y / d/m/Y candidates) into another day's filter | no filter |
| `src/Repository/BackorderFulfillmentEntryRepository.php:130` | `etaBy` filter | Feb 30 filtered as Mar 2 | filter ignored |
| `src/Repository/CartRepository.php:62` | `updatedFrom` filter | same | filter ignored |
| `src/Maxeme/Audit/ActivityLogFilter.php:73` | From/To query | same | no filter |
| `src/Maxeme/Accounting/ReportPeriod.php:102` | From/To query (already round-trip checked) | notice + default | same; one helper |
| `src/Maxeme/Audit/HistorySentence.php:324` | stored audit snapshot stamp | Feb 30 shown as Mar 2; Dec 32 and 25:00 null | null |
| `src/Maxeme/Service/AppointmentService.php:312` | posted start/end (already strict) | DomainException | same; one helper |
| `src/Maxeme/Dto/AppointmentData.php:99` | posted start/end | rolled values used to judge the duration | not judged (the field's `DateTime` constraint refuses the text) |
| `src/Maxeme/Service/InvoiceService.php:75` | posted invoice date (`m/d/Y h:i a`) | a false from `createFromFormat` was chained on: fatal 500 if the DTO check were bypassed | DomainException |
| `src/Maxeme/Controller/ReminderController.php:152` | posted reminder date (DTO `Assert\Date` is strict) | `new` on the text: throws if the constraint were bypassed | field error "Enter a valid date." |
| `src/Maxeme/Legacy/LegacyTableCopier.php:76` | legacy DB stamps, import | Feb 30 stored as Mar 2; `0000-00-00` stored as year -1 | UnexpectedValueException naming the column (stops the copy). Behaviour change: a zero date now stops it |
| `src/Validation/Constraint/ValidNewsPostRequestValidator.php:41` | posted news date | Feb 30 accepted as Mar 2; Dec 32 violation | "Invalid published date." |
| `modules/ProcurementBundle/src/Controller/Admin/AbstractProcurementController.php:319` | typed calendar date (already round-trip checked) | null | same; one helper |
| `modules/ProcurementBundle/src/Reporting/ApAgingReport.php:189` | typed as-of date (already round-trip checked) | null | same; one helper |
| `modules/ProcurementBundle/src/Controller/Admin/VendorBillController.php:1066` (`paidAt`) | posted payment date | Feb 30 recorded as Mar 2 | DomainException |
| `modules/InventoryDepthBundle/src/Command/ExpireLotsCommand.php:72` | `--as-of` option | Feb 30 read as Mar 2 | the existing "--as-of must be a date" error |
| `modules/InventoryDepthBundle/src/Import/DimensionalImportProvider.php:350,376` | CSV/API expiry | Feb 30 stored as Mar 2 | unknown-expiry sentinel / null (the existing treatment of unreadable) |

## Left as safe (not user text, or already guarded)

| Site | Why |
|---|---|
| `src/Service/BusinessDate.php:79` | built from a `DateTimeImmutable`'s own `format('Y-m-d')`, always real |
| `src/Service/Document/DocumentLockService.php:272` | a stored stamp, try/catch, display only |
| `src/Service/Import/ImportLock.php:100` | our own lock file; failure returns null |
| `src/Controller/Admin/InvoiceController.php:3135`'s `new DateTimeImmutable('today')` and other literals (`'now'`, `'today'`, `'+14 days'`, `'@0'`) | constants |
| `src/Maxeme/Accounting/PaymentReport.php:401` | `MAX()` of two stored columns |
| `src/Maxeme/Controller/InvoicePaymentController.php:234` (`isRealDateTime`) | regex plus `checkdate()`, already strict |
| `src/Controller/Admin/ConfigController.php:1330`, `src/Deploy/SystemUpdater.php:83`, `modules/Number1RimImportBundle/src/Service/RimSyncStatus.php:63`, `public/db-admin.php:145` | `strtotime` of a constant or of our own status file; false is handled |
| `src/Command/Demo/*`, `src/Command/SeedDemoDataCommand.php:823`, `modules/*/src/Command/Seed*` | seed data from our own formatter |
| `modules/InventoryDepthBundle/src/Controller/Admin/StockController.php:648`, `modules/ProcurementBundle/src/Controller/Admin/DebitMemoController.php:486`, `ReceivingController.php:645,1406`, `ApAgingController.php:51`, `MinimumShelfLife.php:198` | parsed only after the strict `calendarDate()`, or built from a `DateTime`'s `format()` |
| Twig `\|date` in `templates/` | every use is on an entity `DateTime` (`createdAt`, `occurredAt`, ...) or on `now`, never on text from a request |
| Symfony `Assert\Date` / `Assert\DateTime` constraints | strict already (they check `getLastErrors()`) |

## Covered by the #930/#932 worker (not touched here)

- `src/Maxeme/Controller/ScheduleController.php:52` and `:193` (`createFromFormat('!Y-m-d', $day|$date)` with no warning check; Dec 32 / Feb 30 roll over)
- `src/Maxeme/Schedule/ScheduleCalendar.php:114-115` (`new DateTimeImmutable($date . ' ' . dayStart)`: Dec 32 throws, a 500; Feb 30 rolls)
- `src/Maxeme/Schedule/ScheduleSettings.php:45` (`new DateTimeImmutable($localTime, ...)`)
- `ReminderGenerator.php`, `RecordRules.php`, `DeclinedWorkController.php`, `templates/maxeme/schedule/*`: no parse of request text found in the lines this sweep read, listed for completeness.
