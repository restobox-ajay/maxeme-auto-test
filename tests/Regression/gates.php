<?php

declare(strict_types=1);

/**
 * REGRESSION GATES: every bug fixed from the TO FIX board (todo.restobox.ca project 4), keyed by
 * its task number, with the tests that fail if that bug comes back. Each test was proven RED with its
 * fix reverted or its guard mutated before it was accepted (see docs/qa/REGRESSION_GATES.md).
 *
 * Run them: bin/regression-gate. RegressionGatesTest keeps this list, phpunit.dist.xml's
 * "regression" suite and the files on disk in step, so a gate cannot be dropped silently.
 * A new fix adds its task number and its test(s) here.
 *
 * @return array<int, array{title: string, tests: list<string>}>
 */
return [
    796 => ['title' => "Year-10000 appointment overflow 500s RO pages", 'tests' => [
        'tests/Doctrine/TolerantDateTimeImmutableTypeTest.php',
        'tests/EventSubscriber/InputGateSubscriberTest.php',
        'tests/Functional/AppointmentDateGateCest.php',
        'tests/Functional/AppointmentTimeAndReminderDateCest.php',
        'tests/Functional/UnreadableDateRowDoesNotTakeThePageDownCest.php',
        'tests/Validation/DateBoundsTest.php',
        'tests/Validation/DateRangeOnDtosTest.php',
    ]],
    798 => ['title' => "Duplicate invoice on parallel issue-invoice", 'tests' => [
        'tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php',
        'tests/Maxeme/Concurrency/IssueInvoiceRaceTest.php',
        'tests/Maxeme/Concurrency/QuoteDecisionRaceTest.php',
        'tests/Maxeme/Concurrency/VersionGuardTest.php',
    ]],
    800 => ['title' => "Approve + decline race on a quote", 'tests' => [
        'tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php',
        'tests/Maxeme/Concurrency/IssueInvoiceRaceTest.php',
        'tests/Maxeme/Concurrency/QuoteDecisionRaceTest.php',
        'tests/Maxeme/Concurrency/VersionGuardTest.php',
    ]],
    802 => ['title' => "edit_token race: lost update", 'tests' => [
        'tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php',
        'tests/Maxeme/Concurrency/RepairOrderEditTokenTest.php',
        'tests/Maxeme/Concurrency/VersionGuardTest.php',
    ]],
    804 => ['title' => "Blank edit_token skipped the stale-tab check", 'tests' => [
        'tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php',
        'tests/Maxeme/Concurrency/RepairOrderEditTokenTest.php',
        'tests/Maxeme/Concurrency/VersionGuardTest.php',
    ]],
    806 => ['title' => "Absurd line/fee/total amounts accepted", 'tests' => [
        'tests/Maxeme/Service/RepairOrderWriterLimitsTest.php',
        'tests/Maxeme/Validation/AmountTierTest.php',
        'tests/Maxeme/Validation/RowLimitsTest.php',
        'tests/Maxeme/Validation/TextTest.php',
    ]],
    808 => ['title' => "max_input_vars silently drops services", 'tests' => [
        'tests/Asset/HtaccessRaisesMaxInputVarsTest.php',
        'tests/Maxeme/Service/RepairOrderWriterLimitsTest.php',
        'tests/Maxeme/Validation/AmountTierTest.php',
        'tests/Maxeme/Validation/RowLimitsTest.php',
        'tests/Maxeme/Validation/TextTest.php',
    ]],
    810 => ['title' => "X-HTTP-Method-Override skips CSRF", 'tests' => [
        'tests/Security/MethodOverrideIsOffTest.php',
    ]],
    812 => ['title' => "RO locks on a partial payment", 'tests' => [
        'tests/Maxeme/Service/RepairOrderLockRuleTest.php',
    ]],
    814 => ['title' => "Percent-encoded path bypasses hidden pages", 'tests' => [
        'tests/EventSubscriber/HiddenAdminPageSubscriberTest.php',
    ]],
    816 => ['title' => "Unused module screens reachable", 'tests' => [
        'tests/EventSubscriber/BundleScreenGateSubscriberTest.php',
        'tests/Functional/AdminMenuBuilderCest.php',
    ]],
    818 => ['title' => "Issued invoice far-future date 500s pages", 'tests' => [
        'tests/Doctrine/TolerantDateTimeImmutableTypeTest.php',
        'tests/EventSubscriber/InputGateSubscriberTest.php',
        'tests/Functional/AppointmentDateGateCest.php',
        'tests/Functional/AppointmentTimeAndReminderDateCest.php',
        'tests/Functional/UnreadableDateRowDoesNotTakeThePageDownCest.php',
        'tests/Validation/DateBoundsTest.php',
        'tests/Validation/DateRangeOnDtosTest.php',
    ]],
    820 => ['title' => "Dashboard owed ignores payments", 'tests' => [
        'tests/Maxeme/Service/DashboardOwedTest.php',
    ]],
    822 => ['title' => "Page/id overflow 500s; pager label start>end", 'tests' => [
        'tests/EventSubscriber/NumericRouteIdSubscriberTest.php',
        'tests/Maxeme/Controller/ListFamilyParamsTest.php',
        'tests/Maxeme/Listing/ListPageClampTest.php',
        'tests/Maxeme/Listing/ListQueryTest.php',
    ]],
    826 => ['title' => "Board array params 400 HTML", 'tests' => [
        'tests/EventSubscriber/ArrayParameterSubscriberTest.php',
        'tests/Maxeme/Concurrency/ArrayVersionParamTest.php',
        'tests/Maxeme/Controller/RepairOrderBoardControllerTest.php',
    ]],
    828 => ['title' => "Declined-work add-back race", 'tests' => [
        'tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php',
        'tests/Maxeme/Concurrency/DeclinedWorkAddBackRaceTest.php',
        'tests/Maxeme/Concurrency/VersionGuardTest.php',
    ]],
    830 => ['title' => "Declined-work search \"First Last\"", 'tests' => [
        'tests/Maxeme/Repository/DeclinedWorkSearchTest.php',
    ]],
    832 => ['title' => "Appointment /time free-form dates", 'tests' => [
        'tests/Doctrine/TolerantDateTimeImmutableTypeTest.php',
        'tests/EventSubscriber/InputGateSubscriberTest.php',
        'tests/Functional/AppointmentDateGateCest.php',
        'tests/Functional/AppointmentTimeAndReminderDateCest.php',
        'tests/Functional/UnreadableDateRowDoesNotTakeThePageDownCest.php',
        'tests/Validation/DateBoundsTest.php',
        'tests/Validation/DateRangeOnDtosTest.php',
    ]],
    834 => ['title' => "Appointment edit bypasses status rules", 'tests' => [
        'tests/Maxeme/Service/AppointmentEditRulesTest.php',
    ]],
    836 => ['title' => "Repair appointment edit orphans its RO", 'tests' => [
        'tests/Maxeme/Service/AppointmentEditRulesTest.php',
    ]],
    838 => ['title' => "Reminder terminal-status race", 'tests' => [
        'tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php',
        'tests/Maxeme/Concurrency/ReminderStatusRaceTest.php',
        'tests/Maxeme/Concurrency/VersionGuardTest.php',
    ]],
    840 => ['title' => "Reminder delay reason unbounded", 'tests' => [
        'tests/Maxeme/Controller/ReminderControllerTest.php',
        'tests/Maxeme/Validation/TextTest.php',
    ]],
    842 => ['title' => "Reminder date accepts 0001/9999", 'tests' => [
        'tests/Doctrine/TolerantDateTimeImmutableTypeTest.php',
        'tests/EventSubscriber/InputGateSubscriberTest.php',
        'tests/Functional/AppointmentDateGateCest.php',
        'tests/Functional/AppointmentTimeAndReminderDateCest.php',
        'tests/Functional/UnreadableDateRowDoesNotTakeThePageDownCest.php',
        'tests/Validation/DateBoundsTest.php',
        'tests/Validation/DateRangeOnDtosTest.php',
    ]],
    844 => ['title' => "Moving a card back keeps Done marks", 'tests' => [
        'tests/Maxeme/Service/RepairOrderMoveBackClearsDoneTest.php',
    ]],
    846 => ['title' => "Tax class code renamed while in use", 'tests' => [
        'tests/Maxeme/Service/TaxClassCodeIsNotRenamedWhileInUseTest.php',
    ]],
    848 => ['title' => "Admin email the mailer rejects", 'tests' => [
        'tests/Maxeme/Settings/AdminEmailSettingsTest.php',
        'tests/Maxeme/Validation/TextTest.php',
    ]],
    850 => ['title' => "CSV formula injection; export-log regex", 'tests' => [
        'tests/Asset/BrowserCsvFormulaCellsJsTest.php',
        'tests/Maxeme/Controller/ExportLogRecordTest.php',
        'tests/Maxeme/Validation/NoFormulaNamesTest.php',
    ]],
    852 => ['title' => "Tax names: invisible chars, duplicates, legacy codes", 'tests' => [
        'tests/Maxeme/Controller/SettingsControllerTest.php',
        'tests/Maxeme/Validation/TextTest.php',
    ]],
    854 => ['title' => "Doc prefixes collide; \"0\" prefix", 'tests' => [
        'tests/Maxeme/Controller/DocPrefixSettingsTest.php',
    ]],
    856 => ['title' => "Payment type names, position, _return", 'tests' => [
        'tests/EventSubscriber/ValidationExceptionSubscriberTest.php',
        'tests/Maxeme/Controller/PaymentTypeControllerTest.php',
        'tests/Maxeme/Controller/SafeReturnPathTest.php',
        'tests/Twig/SafeAdminReturnExtensionTest.php',
        'tests/Maxeme/Validation/TextTest.php',
    ]],
    858 => ['title' => "Issued-invoice edit resets qty to 1", 'tests' => [
        'tests/Maxeme/Service/IssuedInvoiceEditTest.php',
    ]],
    860 => ['title' => "Invoice below payments flips to Paid silently", 'tests' => [
        'tests/Maxeme/Service/InvoiceReductionBelowPaymentsTest.php',
    ]],
    866 => ['title' => "Payment types deleted, not archived", 'tests' => [
        'tests/Maxeme/Service/PaymentTypeArchiveTest.php',
    ]],
    868 => ['title' => "Invoice with payments deleted", 'tests' => [
        'tests/Maxeme/Service/InvoiceDeleteWithPaymentsTest.php',
    ]],
    870 => ['title' => "Custom invoice number ahead of sequence", 'tests' => [
        'tests/Maxeme/Service/InvoiceCustomNumberAheadTest.php',
    ]],
    872 => ['title' => "Cancel with payments; tax-share drift; negative fee; impossible dates", 'tests' => [
        'tests/Maxeme/Service/InvoiceAccountingGuardsTest.php',
    ]],
    874 => ['title' => "Oversized upload gives the wrong error", 'tests' => [
        'tests/Upload/UploadTooLargeTest.php',
    ]],
    876 => ['title' => "Directory listings under /uploads /assets", 'tests' => [
        'tests/Asset/HtaccessDisablesDirectoryListingTest.php',
        'tests/Asset/PublicFoldersHaveABlankIndexTest.php',
    ]],
    878 => ['title' => "Admin login throttling", 'tests' => [
        'tests/Security/AdminLoginThrottlingTest.php',
    ]],
    880 => ['title' => "Staff cannot reset their own password", 'tests' => [
        'tests/Maxeme/Security/OwnProfileAccessTest.php',
    ]],
    882 => ['title' => "Reports 500 on large ranges", 'tests' => [
        'tests/Maxeme/Accounting/ReportsStreamTest.php',
    ]],
    884 => ['title' => "Invoice remark: bad UTF-8 flushed then 500", 'tests' => [
        'tests/Maxeme/Controller/InvoiceRemarkTest.php',
        'tests/Maxeme/Validation/TextTest.php',
    ]],
    886 => ['title' => "Login by username lets one account shadow another", 'tests' => [
        'tests/Repository/AdminUserRepositoryLoginTest.php',
    ]],
    888 => ['title' => "Category delete strips switched-off services", 'tests' => [
        'tests/Maxeme/Service/ServiceCategoryDeleteTest.php',
    ]],
    890 => ['title' => "Password >4096 bytes 500s; whitespace-only passwords", 'tests' => [
        'tests/Maxeme/Dto/StaffAccountRequestTest.php',
    ]],
    892 => ['title' => "Duplicate create race 500s", 'tests' => [
        'tests/EventSubscriber/ValidationExceptionSubscriberTest.php',
        'tests/Maxeme/Controller/PaymentTypeControllerTest.php',
    ]],
    894 => ['title' => "Category toggle race; invisible-char names", 'tests' => [
        'tests/EventSubscriber/ConcurrentEditRefusedSubscriberTest.php',
        'tests/Maxeme/Concurrency/ServiceCategoryToggleRaceTest.php',
        'tests/Maxeme/Concurrency/VersionGuardTest.php',
        'tests/Maxeme/Controller/ServiceSetupControllersTest.php',
        'tests/Maxeme/Validation/TextTest.php',
    ]],
    896 => ['title' => "Array fields wipe stored reminder values", 'tests' => [
        'tests/Maxeme/Controller/ServiceSetupControllersTest.php',
        'tests/Maxeme/Validation/TextTest.php',
    ]],
    900 => ['title' => "Front date/duration gate (fix record for 796)", 'tests' => [
        'tests/Doctrine/TolerantDateTimeImmutableTypeTest.php',
        'tests/EventSubscriber/InputGateSubscriberTest.php',
        'tests/Functional/AppointmentDateGateCest.php',
        'tests/Functional/AppointmentTimeAndReminderDateCest.php',
        'tests/Functional/UnreadableDateRowDoesNotTakeThePageDownCest.php',
        'tests/Validation/DateBoundsTest.php',
        'tests/Validation/DateRangeOnDtosTest.php',
    ]],
    903 => ['title' => "One unreadable datetime row 500s whole pages", 'tests' => [
        'tests/Doctrine/TolerantDateTimeImmutableTypeTest.php',
        'tests/EventSubscriber/InputGateSubscriberTest.php',
        'tests/Functional/AppointmentDateGateCest.php',
        'tests/Functional/AppointmentTimeAndReminderDateCest.php',
        'tests/Functional/UnreadableDateRowDoesNotTakeThePageDownCest.php',
        'tests/Validation/DateBoundsTest.php',
        'tests/Validation/DateRangeOnDtosTest.php',
    ]],
    906 => ['title' => "Editing a past invoice re-taxes it at today's rate", 'tests' => [
        'tests/Maxeme/Service/InvoiceKeepsItsRatesTest.php',
    ]],
    908 => ['title' => "RO taxability read live from the catalogue", 'tests' => [
        'tests/Maxeme/Accounting/RepairOrderKeepsItsTaxesTest.php',
        'tests/Migrations/RepairOrderTaxesFrozenBackfillTest.php',
    ]],
    930 => ['title' => "Impossible dates (Dec 32, 25:00) pass the gate, roll over or 500", 'tests' => [
        'tests/EventSubscriber/InputGateSubscriberTest.php',
        'tests/Maxeme/Schedule/ImpossibleDatesTest.php',
        'tests/Validation/DateParseSitesTest.php',
        'tests/Validation/StrictDateTest.php',
    ]],
    932 => ['title' => "Unreadable appointment start 500s the booking form re-render", 'tests' => [
        'tests/Maxeme/Schedule/AppointmentFormUnreadableStartTest.php',
    ]],
    913 => ['title' => "Product Default Price unvalidated", 'tests' => [
        'tests/Validation/Constraint/ProductDefaultPriceTest.php',
    ]],
    926 => ['title' => "Invoice builder refused/truncated fractional quantities", 'tests' => [
        'tests/Maxeme/Service/InvoiceFractionalQuantityTest.php',
    ]],
    940 => ['title' => "Category deleted while its only service is deleted (restorable)", 'tests' => [
        'tests/Maxeme/Service/ServiceCategoryDeleteTest.php',
    ]],
    632 => ['title' => "Refund invoices: negative totals refused; \"$80\" / \"1,250.00\" prices; blank legacy price", 'tests' => [
        'tests/Maxeme/Legacy/LegacyMoneyTest.php',
        'tests/Maxeme/Service/NegativeTotalsAndMoneyTextTest.php',
    ]],
    612 => ['title' => "Invoice totals: Subtotal after the discount, one shared totals partial", 'tests' => [
        'tests/Maxeme/Service/InvoiceTotalsLayoutTest.php',
    ]],
    607 => ['title' => "Old vehicle/client data fails the new rules on import and on edit", 'tests' => [
        'tests/Maxeme/Legacy/LegacyFieldCleaningTest.php',
        'tests/Maxeme/Service/LegacyValueDoesNotBlockEditTest.php',
        'tests/Maxeme/Concurrency/SharedVinNeverBlocksTest.php',
    ]],
    'ADR-017' => ['title' => "No GitHub Actions / CI in this repo (org owner decision)", 'tests' => [
        'tests/Architecture/NoCiWorkflowsTest.php',
    ]],
];
