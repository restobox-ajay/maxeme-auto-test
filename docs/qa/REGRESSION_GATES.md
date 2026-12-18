# Regression gates

Every bug fixed from the TO FIX board has at least one test that fails if the bug comes back.
Source of truth: `tests/Regression/gates.php`. Run them all with `bin/regression-gate` (locally, before every merge; there is no CI in this repo, see ADR-017 in docs/maxeme/DECISIONS.md).

**How each gate was accepted:** the fix was reverted (or its guard mutated) and the test had to go RED, then green with the fix restored. A test that stays green without its fix is not a gate.

| Task | Bug | Gate tests |
|---|---|---|
| #796 | Year-10000 appointment overflow 500s RO pages | `tests/Doctrine/TolerantDateTimeImmutableTypeTest.php`<br>`tests/EventSubscriber/InputGateSubscriberTest.php`<br>`tests/Functional/AppointmentDateGateCest.php`<br>`tests/Functional/AppointmentTimeAndReminderDateCest.php`<br>`tests/Functional/UnreadableDateRowDoesNotTakeThePageDownCest.php`<br>`tests/Validation/DateBoundsTest.php`<br>`tests/Validation/DateRangeOnDtosTest.php` |
| #798 | Duplicate invoice on parallel issue-invoice | `tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php`<br>`tests/Maxeme/Concurrency/IssueInvoiceRaceTest.php`<br>`tests/Maxeme/Concurrency/QuoteDecisionRaceTest.php`<br>`tests/Maxeme/Concurrency/VersionGuardTest.php` |
| #800 | Approve + decline race on a quote | `tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php`<br>`tests/Maxeme/Concurrency/IssueInvoiceRaceTest.php`<br>`tests/Maxeme/Concurrency/QuoteDecisionRaceTest.php`<br>`tests/Maxeme/Concurrency/VersionGuardTest.php` |
| #802 | edit_token race: lost update | `tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php`<br>`tests/Maxeme/Concurrency/RepairOrderEditTokenTest.php`<br>`tests/Maxeme/Concurrency/VersionGuardTest.php` |
| #804 | Blank edit_token skipped the stale-tab check | `tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php`<br>`tests/Maxeme/Concurrency/RepairOrderEditTokenTest.php`<br>`tests/Maxeme/Concurrency/VersionGuardTest.php` |
| #806 | Absurd line/fee/total amounts accepted | `tests/Maxeme/Service/RepairOrderWriterLimitsTest.php`<br>`tests/Maxeme/Validation/AmountTierTest.php`<br>`tests/Maxeme/Validation/RowLimitsTest.php`<br>`tests/Maxeme/Validation/TextTest.php` |
| #808 | max_input_vars silently drops services | `tests/Asset/HtaccessRaisesMaxInputVarsTest.php`<br>`tests/Maxeme/Service/RepairOrderWriterLimitsTest.php`<br>`tests/Maxeme/Validation/AmountTierTest.php`<br>`tests/Maxeme/Validation/RowLimitsTest.php`<br>`tests/Maxeme/Validation/TextTest.php` |
| #810 | X-HTTP-Method-Override skips CSRF | `tests/Security/MethodOverrideIsOffTest.php` |
| #812 | RO locks on a partial payment | `tests/Maxeme/Service/RepairOrderLockRuleTest.php` |
| #814 | Percent-encoded path bypasses hidden pages | `tests/EventSubscriber/HiddenAdminPageSubscriberTest.php` |
| #816 | Unused module screens reachable | `tests/EventSubscriber/BundleScreenGateSubscriberTest.php`<br>`tests/Functional/AdminMenuBuilderCest.php` |
| #818 | Issued invoice far-future date 500s pages | `tests/Doctrine/TolerantDateTimeImmutableTypeTest.php`<br>`tests/EventSubscriber/InputGateSubscriberTest.php`<br>`tests/Functional/AppointmentDateGateCest.php`<br>`tests/Functional/AppointmentTimeAndReminderDateCest.php`<br>`tests/Functional/UnreadableDateRowDoesNotTakeThePageDownCest.php`<br>`tests/Validation/DateBoundsTest.php`<br>`tests/Validation/DateRangeOnDtosTest.php` |
| #820 | Dashboard owed ignores payments | `tests/Maxeme/Service/DashboardOwedTest.php` |
| #822 | Page/id overflow 500s; pager label start>end | `tests/EventSubscriber/NumericRouteIdSubscriberTest.php`<br>`tests/Maxeme/Controller/ListFamilyParamsTest.php`<br>`tests/Maxeme/Listing/ListPageClampTest.php`<br>`tests/Maxeme/Listing/ListQueryTest.php` |
| #826 | Board array params 400 HTML; array `version[]` on declined-work add, reminder status, category toggle | `tests/EventSubscriber/ArrayParameterSubscriberTest.php`<br>`tests/Maxeme/Concurrency/ArrayVersionParamTest.php`<br>`tests/Maxeme/Controller/RepairOrderBoardControllerTest.php` |
| #828 | Declined-work add-back race | `tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php`<br>`tests/Maxeme/Concurrency/DeclinedWorkAddBackRaceTest.php`<br>`tests/Maxeme/Concurrency/VersionGuardTest.php` |
| #830 | Declined-work search "First Last" | `tests/Maxeme/Repository/DeclinedWorkSearchTest.php` |
| #832 | Appointment /time free-form dates | `tests/Doctrine/TolerantDateTimeImmutableTypeTest.php`<br>`tests/EventSubscriber/InputGateSubscriberTest.php`<br>`tests/Functional/AppointmentDateGateCest.php`<br>`tests/Functional/AppointmentTimeAndReminderDateCest.php`<br>`tests/Functional/UnreadableDateRowDoesNotTakeThePageDownCest.php`<br>`tests/Validation/DateBoundsTest.php`<br>`tests/Validation/DateRangeOnDtosTest.php` |
| #834 | Appointment edit bypasses status rules | `tests/Maxeme/Service/AppointmentEditRulesTest.php` |
| #836 | Repair appointment edit orphans its RO | `tests/Maxeme/Service/AppointmentEditRulesTest.php` |
| #838 | Reminder terminal-status race | `tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php`<br>`tests/Maxeme/Concurrency/ReminderStatusRaceTest.php`<br>`tests/Maxeme/Concurrency/VersionGuardTest.php` |
| #840 | Reminder delay reason unbounded | `tests/Maxeme/Controller/ReminderControllerTest.php`<br>`tests/Maxeme/Validation/TextTest.php` |
| #842 | Reminder date accepts 0001/9999 | `tests/Doctrine/TolerantDateTimeImmutableTypeTest.php`<br>`tests/EventSubscriber/InputGateSubscriberTest.php`<br>`tests/Functional/AppointmentDateGateCest.php`<br>`tests/Functional/AppointmentTimeAndReminderDateCest.php`<br>`tests/Functional/UnreadableDateRowDoesNotTakeThePageDownCest.php`<br>`tests/Validation/DateBoundsTest.php`<br>`tests/Validation/DateRangeOnDtosTest.php` |
| #844 | Moving a card back keeps Done marks | `tests/Maxeme/Service/RepairOrderMoveBackClearsDoneTest.php` |
| #846 | Tax class code renamed while in use | `tests/Maxeme/Service/TaxClassCodeIsNotRenamedWhileInUseTest.php` |
| #848 | Admin email the mailer rejects | `tests/Maxeme/Settings/AdminEmailSettingsTest.php`<br>`tests/Maxeme/Validation/TextTest.php` |
| #850 | CSV formula injection; export-log regex | `tests/Asset/BrowserCsvFormulaCellsJsTest.php`<br>`tests/Maxeme/Controller/ExportLogRecordTest.php`<br>`tests/Maxeme/Validation/NoFormulaNamesTest.php` |
| #852 | Tax names: invisible chars, duplicates, legacy codes | `tests/Maxeme/Controller/SettingsControllerTest.php`<br>`tests/Maxeme/Validation/TextTest.php` |
| #854 | Doc prefixes collide; "0" prefix | `tests/Maxeme/Controller/DocPrefixSettingsTest.php` |
| #856 | Payment type names, position, _return | `tests/EventSubscriber/ValidationExceptionSubscriberTest.php`<br>`tests/Maxeme/Controller/PaymentTypeControllerTest.php`<br>`tests/Maxeme/Validation/TextTest.php`<br>`tests/Maxeme/Controller/SafeReturnPathTest.php`<br>`tests/Twig/SafeAdminReturnExtensionTest.php` |
| #858 | Issued-invoice edit resets qty to 1 | `tests/Maxeme/Service/IssuedInvoiceEditTest.php` |
| #860 | Invoice below payments flips to Paid silently | `tests/Maxeme/Service/InvoiceReductionBelowPaymentsTest.php` |
| #866 | Payment types deleted, not archived | `tests/Maxeme/Service/PaymentTypeArchiveTest.php` |
| #868 | Invoice with payments deleted | `tests/Maxeme/Service/InvoiceDeleteWithPaymentsTest.php` |
| #870 | Custom invoice number ahead of sequence | `tests/Maxeme/Service/InvoiceCustomNumberAheadTest.php` |
| #872 | Cancel with payments; tax-share drift; negative fee; impossible dates | `tests/Maxeme/Service/InvoiceAccountingGuardsTest.php` |
| #874 | Oversized upload gives the wrong error | `tests/Upload/UploadTooLargeTest.php` |
| #876 | Directory listings under /uploads /assets | `tests/Asset/PublicFoldersHaveABlankIndexTest.php`<br>`tests/Asset/HtaccessDisablesDirectoryListingTest.php` |
| #878 | Admin login throttling | `tests/Security/AdminLoginThrottlingTest.php` |
| #880 | Staff cannot reset their own password | `tests/Maxeme/Security/OwnProfileAccessTest.php` |
| #882 | Reports 500 on large ranges | `tests/Maxeme/Accounting/ReportsStreamTest.php` |
| #884 | Invoice remark: bad UTF-8 flushed then 500 | `tests/Maxeme/Controller/InvoiceRemarkTest.php`<br>`tests/Maxeme/Validation/TextTest.php` |
| #886 | Login by username lets one account shadow another | `tests/Repository/AdminUserRepositoryLoginTest.php` |
| #888 | Category delete strips switched-off services | `tests/Maxeme/Service/ServiceCategoryDeleteTest.php` |
| #890 | Password >4096 bytes 500s; whitespace-only passwords | `tests/Maxeme/Dto/StaffAccountRequestTest.php` |
| #892 | Duplicate create race 500s | `tests/EventSubscriber/ValidationExceptionSubscriberTest.php`<br>`tests/Maxeme/Controller/PaymentTypeControllerTest.php` |
| #894 | Category toggle race; invisible-char names | `tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php`<br>`tests/Maxeme/Concurrency/ServiceCategoryToggleRaceTest.php`<br>`tests/Maxeme/Concurrency/VersionGuardTest.php`<br>`tests/Maxeme/Controller/ServiceSetupControllersTest.php`<br>`tests/Maxeme/Validation/TextTest.php` |
| #896 | Array fields wipe stored reminder values | `tests/Maxeme/Controller/ServiceSetupControllersTest.php`<br>`tests/Maxeme/Validation/TextTest.php` |
| #900 | Front date/duration gate (fix record for 796) | `tests/Doctrine/TolerantDateTimeImmutableTypeTest.php`<br>`tests/EventSubscriber/InputGateSubscriberTest.php`<br>`tests/Functional/AppointmentDateGateCest.php`<br>`tests/Functional/AppointmentTimeAndReminderDateCest.php`<br>`tests/Functional/UnreadableDateRowDoesNotTakeThePageDownCest.php`<br>`tests/Validation/DateBoundsTest.php`<br>`tests/Validation/DateRangeOnDtosTest.php` |
| #903 | One unreadable datetime row 500s whole pages | `tests/Doctrine/TolerantDateTimeImmutableTypeTest.php`<br>`tests/EventSubscriber/InputGateSubscriberTest.php`<br>`tests/Functional/AppointmentDateGateCest.php`<br>`tests/Functional/AppointmentTimeAndReminderDateCest.php`<br>`tests/Functional/UnreadableDateRowDoesNotTakeThePageDownCest.php`<br>`tests/Validation/DateBoundsTest.php`<br>`tests/Validation/DateRangeOnDtosTest.php` |
| #906 | Editing a past invoice re-taxes it at today's rate | `tests/Maxeme/Service/InvoiceKeepsItsRatesTest.php` |
| #908 | RO taxability read live from the catalogue | `tests/Maxeme/Accounting/RepairOrderKeepsItsTaxesTest.php`<br>`tests/Migrations/RepairOrderTaxesFrozenBackfillTest.php` |
| #930 | Impossible dates (Dec 32, 25:00) pass the gate, roll over or 500 | `tests/EventSubscriber/InputGateSubscriberTest.php`<br>`tests/Maxeme/Schedule/ImpossibleDatesTest.php`<br>`tests/Validation/DateParseSitesTest.php`<br>`tests/Validation/StrictDateTest.php` |
| #932 | Unreadable appointment start 500s the booking form re-render | `tests/Maxeme/Schedule/AppointmentFormUnreadableStartTest.php` |
| #607 | Old vehicle/client data (N/A plates, bad VINs, "84436 MILE", odd years, phones with notes, bad emails) fails the new rules on import and blocks editing | `tests/Maxeme/Legacy/LegacyFieldCleaningTest.php`<br>`tests/Maxeme/Service/LegacyValueDoesNotBlockEditTest.php`<br>`tests/Maxeme/Concurrency/SharedVinNeverBlocksTest.php` (a shared VIN never blocks or deactivates; the vehicle id is the key) |
| #913 | Product Default Price unvalidated | `tests/Validation/Constraint/ProductDefaultPriceTest.php` |
| #926 | Invoice builder refused/truncated fractional quantities | `tests/Maxeme/Service/InvoiceFractionalQuantityTest.php` |
| #940 | Category deleted while its only service is deleted (restorable) | `tests/Maxeme/Service/ServiceCategoryDeleteTest.php` |
| #632 | Refund invoices: negative totals refused; "$80" / "1,250.00" prices; blank legacy price | `tests/Maxeme/Legacy/LegacyMoneyTest.php`<br>`tests/Maxeme/Service/NegativeTotalsAndMoneyTextTest.php` |
| #612 | Invoice totals: Subtotal after the discount, one shared totals partial | `tests/Maxeme/Service/InvoiceTotalsLayoutTest.php` |

## Adding a gate
1. Write the test first; prove it RED on the unfixed code (or with the guard mutated).
2. Add the task number, title and test path to `tests/Regression/gates.php`.
3. Add a `Test.php` file to the `regression` suite in `phpunit.dist.xml` (Cests are picked up from gates.php by `bin/regression-gate`).
4. `RegressionGatesTest` fails until 2 and 3 agree.
| ADR-017 | No GitHub Actions / CI in this repo (org owner decision) | `tests/Architecture/NoCiWorkflowsTest.php` |
