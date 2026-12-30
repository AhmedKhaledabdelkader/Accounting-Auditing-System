<?php

/*
 * The Ministry of Commerce «قوائم» filing (2026-12-27): the iFile Excel workbook (IRIS iFile, taxonomy «Other sectors v3.0»)
 * filled from a version of the financial statements. The auditor opens it in Excel with the iFile add-in, which makes the XBRL
 * file that is uploaded to Qawaem: the platform fills the workbook, it never files.
 *
 * Elements are named as the workbook's column A has them, without their prefix (mci-sas_, mci-dei_, mci-isa_); a name the
 * workbook has twice is told apart by its label role (`Name@periodStartLabel`). Each figure goes in with the sign of the
 * formula that adds it up (a −1 in the total: the figure written positive), worked out from the workbook itself.
 */
return [
    // The template in force, and the ones before it (a new one: the platform admin puts it here and adds its entry first).
    'templates' => [
        'other-sectors-v3.0-2025' => [
            'file' => 'templates/mci/other-sectors-v3.0-2025.xlsx',
            'taxonomy' => 'Other sectors v3.0',
            'label_ar' => 'القطاعات الأخرى - الإصدار 3.0 (2025)',
        ],
    ],
    'template' => 'other-sectors-v3.0-2025',

    // The sheets the standalone filing shows (current / non-current, expenses by function, OCI net of tax, indirect cash flows).
    'sheets' => [
        'input' => 'بيانات الادخال',
        'auditor' => 'تقرير المراجع',
        'financial_position' => 'مركز مالي متداول غير متداول',
        'profit_or_loss' => 'ربح وخسارة حسب الوظيفه',
        'oci' => 'دخل شامل بعد الضريبة',
        'cash_flows' => 'تدفقات نقدية غير مباشرة',
        'changes_in_equity' => 'حقوق الملكية',
        'startup' => 'StartUp',
    ],
    // Statement sheets: the element column, the label column and the two years.
    'columns' => ['element' => 'A', 'label' => 'F', 'label_en' => 'E', 'current' => 'G', 'comparative' => 'H'],

    /*
     * Our lines → where they go: [our statement, MCI sheet, default element, other elements the auditor may choose]. Several of
     * our lines may go to one element (they are added). `review`: the default is a guess the auditor should look at.
     */
    'lines' => [
        // Financial position (our lines positive on their side).
        'sofp.ppe' => ['financial_position', 'PropertyPlantAndEquipment', ['ConstructionInProgress']],
        'sofp.other_assets' => ['financial_position', 'OtherNonCurrentAssets', []],
        'sofp.investment_property' => ['financial_position', 'InvestmentProperties', []],
        'sofp.intangible_assets' => ['financial_position', 'IntangibleAssetsOtherThanGoodwill', ['Goodwill']],
        'sofp.associates' => ['financial_position', 'InvestmentsInAssociates', ['InvestmentsInJointVentures']],
        'sofp.fvoci_investments' => ['financial_position', 'FinancialAssetsAtFairValueThroughOtherComprehensiveIncome', ['InvestingInEquityInstruments']],
        'sofp.amortised_cost_non_current' => ['financial_position', 'FinancialInvestmentsIncludedInAmortizedCostNonCurrent', []],
        'sofp.inventory' => ['financial_position', 'InventoriesCurrent', []],
        'sofp.contract_assets' => ['financial_position', 'ContractsAssets', ['WorkInProgressUnbilledRevenue']],
        'sofp.trade_receivables' => ['financial_position', 'TradeAndOtherReceivables', []],
        'sofp.prepayments_other_receivables' => ['financial_position', 'PrepaidExpensesAndOtherCurrentAssets', ['OtherCurrentAssets']],
        'sofp.amortised_cost_current' => ['financial_position', 'FinancialInvestmentsIncludedInAmortizedCostCurrent', []],
        'sofp.due_from_related_parties' => ['financial_position', 'TradeAndOtherCurrentReceivablesDueFromRelatedParties', []],
        'sofp.murabaha_deposits' => ['financial_position', 'ShortTermDepositsNotClassifiedAsCashEquivalents', []],
        'sofp.cash' => ['financial_position', 'CashAndBankBalances', []],
        'sofp.share_capital' => ['financial_position', 'Capital', []],
        'sofp.statutory_reserve' => ['financial_position', 'StatutoryReserve', []],
        'sofp.other_reserves' => ['financial_position', 'MiscellaneousReserves', ['GeneralReserve', 'VoluntaryReserve', 'AssetRevaluationReserve', 'ActuarialReserve', 'FairValueReserveOfFinancialAssetsAtFVOCI'], 'review'],
        'sofp.retained_earnings' => ['financial_position', 'RetainedEarningsAccumulatedLosses', []],
        'sofp.partners_current_equity' => ['financial_position', 'OtherComponentsOfEquity', ['AdditionalPaidInCapital'], 'review'],
        'sofp.murabaha_loans_non_current' => ['financial_position', 'MurabahasLiabilitiesNonCurrent', ['DebtSecuritiesTermLoansBorrowingsAndSukuksInIssueNonCurrent']],
        'sofp.lease_liabilities_non_current' => ['financial_position', 'FinanceLeaseLiabilitiesNonCurrent', []],
        'sofp.employee_benefits' => ['financial_position', 'RecognisedLiabilitiesDefinedBenefitPlanNonCurrent', ['ProvisionsForEmployeeBenefitsNonCurrent']],
        'sofp.due_to_related_parties_non_current' => ['financial_position', 'TradeAndOtherNonCurrentPayablesToRelatedParties', []],
        'sofp.trade_payables' => ['financial_position', 'TradeAndOtherPayables', []],
        'sofp.murabaha_loans_current' => ['financial_position', 'MurabahasLiabilitiesCurrent', ['DebtSecuritiesTermLoansBorrowingsAndSukuksInIssueCurrent']],
        'sofp.lease_liabilities_current' => ['financial_position', 'FinanceLeaseLiabilitiesCurrent', []],
        'sofp.bank_overdraft' => ['financial_position', 'BankOverdraftsNotClassifiedAsCashEquivalents', []],
        'sofp.contract_liabilities' => ['financial_position', 'UnearnedRevenue', ['DepositsAdvancesFromCustomersCurrent']],
        'sofp.dividends_payable' => ['financial_position', 'DividendsPayable', []],
        'sofp.accruals_other_payables' => ['financial_position', 'AccruedExpenses', ['OtherCurrentLiabilities']],
        'sofp.due_to_related_parties' => ['financial_position', 'TradeAndOtherCurrentPayablesToRelatedParties', []],
        'sofp.partners_current_liability' => ['financial_position', 'TradeAndOtherCurrentPayablesToRelatedParties', ['OtherCurrentLiabilities']],
        'sofp.zakat_provision' => ['financial_position', 'ZakatLiabilitiesCurrent', []],
        'sofp.income_tax_provision' => ['financial_position', 'IncomeTaxLiabilitiesCurrent', []],
        'sofp.other_provisions' => ['financial_position', 'OtherProvisionsCurrent', []],

        // Profit or loss (ours: income +, expenses −; the workbook's totals take its expenses away: written positive).
        'is.revenue' => ['profit_or_loss', 'RevenueFromSaleOfGoods', ['RevenueFromRenderingOfServices', 'RevenueFromConstructionContracts', 'RentalIncome', 'RevenueFromEcommerceTransactions', 'OtherRevenue'], 'review'],
        'is.cost_of_revenue' => ['profit_or_loss', 'CostOfRevenue', ['CostOfSales']],
        'is.selling_marketing' => ['profit_or_loss', 'SellingAndDistributionExpenses', []],
        'is.general_admin' => ['profit_or_loss', 'GeneralAndAdministrativeExpenses', []],
        'is.depreciation' => ['profit_or_loss', 'DepreciationAndAmortisationExpense', []],
        'is.amortisation' => ['profit_or_loss', 'DepreciationAndAmortisationExpense', []],
        'is.other_expenses' => ['profit_or_loss', 'OtherExpenseByFunction', []],
        'is.other_income' => ['profit_or_loss', 'OtherIncome', []],
        'is.impairment_losses' => ['profit_or_loss', 'ExpectedCreditLosses', ['OtherExpenseByFunction']],
        'is.impairment_reversals' => ['profit_or_loss', 'ExpectedCreditLosses', ['OtherIncome']],
        'is.finance_cost' => ['profit_or_loss', 'FinanceCosts', []],
        'is.dividend_income' => ['profit_or_loss', 'NetGainsAndLossesOnFinancialInstrument', ['OtherIncome']],
        'is.share_of_associates' => ['profit_or_loss', 'ShareOfProfitLossOfAssociatesAccountedForUsingEquityMethod', ['ShareOfProfitLossOfJointVenturesAccountedForUsingEquityMethod']],
        'is.zakat' => ['profit_or_loss', 'ZakatExpenseContinuingOperations', []],
        'is.income_tax' => ['profit_or_loss', 'IncomeTaxExpenseContinuingOperations', []],

        // Other comprehensive income (net of tax).
        'is.oci_revaluation' => ['oci', 'OtherComprehensiveIncomeNetOfTaxGainsLossesOnRevaluationOfPropertyPlantAndEquipment', []],
        'is.oci_fvoci' => ['oci', 'OtherComprehensiveIncomeNetOfTaxGainsLossesOnRevaluationOthers', ['MiscellaneousOtherComprehensiveIncomeThatWillNotBeReclassifiedToProfitOrLossNetOfTax']],
        'is.oci_actuarial' => ['oci', 'OtherComprehensiveIncomeNetOfTaxGainsLossesOnRemeasurementsOfDefinedBenefitPlans', []],
        'is.oci_translation' => ['oci', 'GainsLossesOnExchangeDifferencesOnTranslationNetOfTax', []],
        'is.oci_cash_flow_hedge' => ['oci', 'GainsLossesOnCashFlowHedgesNetOfTax', []],
        'is.oci_hedge_reclassification' => ['oci', 'ReclassificationAdjustmentsOnCashFlowHedgesNetOfTax', []],
        'is.oci_associates' => ['oci', 'ShareOfOtherComprehensiveIncomeOfAssociatesAndJointVenturesAccountedForUsingEquityMethodThatWillBeReclassifiedToProfitOrLossNetOfTax', []],

        // Cash flows, indirect (ours: inflows +, outflows −; the workbook's payments written positive).
        'cf.profit_before_zakat' => ['cash_flows', 'ProfitLossBeforeZakatAndIncomeTaxContinuingOperations', []],
        'cf.depreciation_ppe' => ['cash_flows', 'AdjustmentsForDepreciationAndAmortisationExpenseAndImpairmentLossReversalOfImpairmentLossRecognisedInProfitOrLossTangibleAssets', []],
        'cf.depreciation_investment_property' => ['cash_flows', 'AdjustmentsForDepreciationAndAmortisationExpenseOthers', []],
        'cf.amortisation_intangibles' => ['cash_flows', 'AdjustmentsForDepreciationAndAmortisationExpenseAndImpairmentLossReversalOfImpairmentLossRecognisedInProfitOrLossIntangibleAssets', []],
        'cf.amortisation_other_assets' => ['cash_flows', 'AdjustmentsForDepreciationAndAmortisationExpenseOthers', []],
        'cf.eosb_charge' => ['cash_flows', 'AdjustmentsForProvisionForLiabilitiesAndEmployeeBenefits', []],
        'cf.receivables_impairment' => ['cash_flows', 'AdjustmentsForImpairmentLossReversalOfImpairmentLossOnAllowanceForExpectedCreditLosses', []],
        'cf.inventory_writedown' => ['cash_flows', 'AdjustmentsForProvisionsOthers', []],
        'cf.finance_cost' => ['cash_flows', 'AdjustmentsForFinanceCost', []],
        'cf.disposal_gain_loss' => ['cash_flows', 'AdjustmentsForLossesGainsOnSaleDisposalOfTangibleAssets', []],
        'cf.fx_gain_loss' => ['cash_flows', 'OtherAdjustmentsForNonCashItems', ['AdjustmentsForExchangeDifferencesOnTranslation']],
        'cf.provisions_released' => ['cash_flows', 'AdjustmentsForProvisionsOthers', []],
        'cf.share_of_associates' => ['cash_flows', 'AdjustmentsForShareOfResultsOfSubsidiariesAndAssociates', []],
        'cf.prior_year_adjustments' => ['cash_flows', 'OtherAdjustmentsToReconcileProfitLoss', []],
        'cf.other_retained_movements' => ['cash_flows', 'OtherAdjustmentsToReconcileProfitLoss', []],
        'cf.oci_noncash' => ['cash_flows', 'OtherAdjustmentsToReconcileProfitLoss', []],
        'cf.wc_inventory' => ['cash_flows', 'AdjustmentsForDecreaseIncreaseInInventories', []],
        'cf.wc_contract_assets' => ['cash_flows', 'AdjustmentsForDecreaseIncreaseInOtherCurrentAssets', []],
        'cf.wc_trade_receivables' => ['cash_flows', 'AdjustmentsForDecreaseIncreaseInTradeReceivables', []],
        'cf.wc_prepayments_other_receivables' => ['cash_flows', 'AdjustmentsForDecreaseIncreaseInPrepaidExpensesAndOtherReceivables', []],
        'cf.wc_due_from_related_parties' => ['cash_flows', 'AdjustmentsForIncreaseDecreaseInDueToRelatedParties', []],
        'cf.wc_trade_payables' => ['cash_flows', 'AdjustmentsForIncreaseDecreaseInTradePayables', []],
        'cf.wc_accruals_other_payables' => ['cash_flows', 'AdjustmentsForIncreaseDecreaseInAccruedExpensesAndOtherPayables', []],
        'cf.wc_contract_liabilities' => ['cash_flows', 'AdjustmentsForDecreaseIncreaseInUnearnedRevenue', []],
        'cf.wc_due_to_related_parties' => ['cash_flows', 'AdjustmentsForIncreaseDecreaseInDueToRelatedParties', []],
        'cf.wc_other_provisions' => ['cash_flows', 'AdjustmentsForIncreaseDecreaseInOtherCurrentLiabilities', []],
        'cf.eosb_paid' => ['cash_flows', 'AdjustmentsForIncreaseDecreaseInProvisionsForPaymentsAndEmployeeDefinedBenefitObligations', []],
        'cf.zakat_paid' => ['cash_flows', 'ZakatExpensesPaidRefundClassifiedAsOperatingActivities', []],
        'cf.income_tax_paid' => ['cash_flows', 'IncomeTaxesPaidRefundClassifiedAsOperatingActivities', []],
        'cf.finance_cost_paid' => ['cash_flows', 'InterestPaidClassifiedAsOperatingActivities', ['FinanceCostPaidClassifiedAsFinancingActivities']],
        'cf.ppe_purchases' => ['cash_flows', 'PurchaseOfPropertyPlantAndEquipmentClassifiedAsInvestingActivities', []],
        'cf.ppe_disposal_proceeds' => ['cash_flows', 'ProceedsFromSalesOfPropertyPlantAndEquipmentClassifiedAsInvestingActivities', []],
        'cf.cwip_payments' => ['cash_flows', 'PurchaseOfPropertyPlantAndEquipmentClassifiedAsInvestingActivities', []],
        'cf.investment_property_purchases' => ['cash_flows', 'PurchaseOfInvestmentProperty', []],
        'cf.investment_property_disposal_proceeds' => ['cash_flows', 'ProceedsFromSalesOfInvestmentProperty', []],
        'cf.intangible_purchases' => ['cash_flows', 'PurchaseOfIntangibleAssetsClassifiedAsInvestingActivities', []],
        'cf.intangible_disposal_proceeds' => ['cash_flows', 'ProceedsFromSalesOfIntangibleAssetsClassifiedAsInvestingActivities', []],
        'cf.other_assets_payments' => ['cash_flows', 'PurchaseOfOtherLongTermAssetsClassifiedAsInvestingActivities', []],
        'cf.equity_investment_purchases' => ['cash_flows', 'CashPaymentsToAcquireEquityOrDebtInstrumentsOfOtherEntitiesClassifiedAsInvestingActivities', []],
        'cf.equity_investment_proceeds' => ['cash_flows', 'CashReceiptsFromSalesOfEquityOrDebtInstrumentsOfOtherEntitiesClassifiedAsInvestingActivities', []],
        // Net movements (either sign) go to «other» rows, which add with +1.
        'cf.associates_investment' => ['cash_flows', 'OtherInflowsOutflowsOfCashClassifiedAsInvestingActivities', []],
        'cf.amortised_cost_investments' => ['cash_flows', 'OtherInflowsOutflowsOfCashClassifiedAsInvestingActivities', []],
        'cf.murabaha_deposits' => ['cash_flows', 'OtherInflowsOutflowsOfCashClassifiedAsInvestingActivities', []],
        'cf.loans_drawn' => ['cash_flows', 'ProceedsFromDebtSecuritiesTermLoansBorrowingsSukuksAndMurabahasClassifiedAsFinancingActivities', []],
        'cf.loans_repaid' => ['cash_flows', 'RepaymentOfDebtSecuritiesTermLoansBorrowingsSukuksAndMurabahasClassifiedAsFinancingActivities', []],
        'cf.lease_payments' => ['cash_flows', 'PaymentsOfLeaseLiabilitiesClassifiedAsFinancingActivities', []],
        'cf.capital_increase' => ['cash_flows', 'ProceedsFromIssuingShares', []],
        'cf.partners_current' => ['cash_flows', 'OtherInflowsOutflowsOfCashClassifiedAsFinancingActivities', []],
        'cf.due_to_related_parties_non_current' => ['cash_flows', 'OtherInflowsOutflowsOfCashClassifiedAsFinancingActivities', []],
        'cf.dividends_paid' => ['cash_flows', 'DividendsPaidToEquityHoldersClassifiedAsFinancingActivities', []],
        'cf.bank_overdraft' => ['cash_flows', 'OtherInflowsOutflowsOfCashClassifiedAsFinancingActivities', []],
        'cf.opening_cash' => ['cash_flows', 'CashAndCashEquivalents@periodStartLabel', []],
    ],
    // Lines that are information, not a figure of the statement (none goes into the workbook).
    'skip' => ['cf.noncash_distributions_to_partners', 'cf.noncash_new_leases'],

    // Our totals against the workbook's (the same figure in both, or the file is not given).
    'totals' => [
        'sofp.total_current_assets' => ['financial_position', 'CurrentAssets'],
        'sofp.total_non_current_assets' => ['financial_position', 'NonCurrentAssets'],
        'sofp.total_assets' => ['financial_position', 'Assets'],
        'sofp.total_current_liabilities' => ['financial_position', 'CurrentLiabilities'],
        'sofp.total_non_current_liabilities' => ['financial_position', 'NonCurrentLiabilities'],
        'sofp.total_liabilities' => ['financial_position', 'Liabilities'],
        'sofp.total_equity' => ['financial_position', 'Equity'],
        'sofp.total_equity_and_liabilities' => ['financial_position', 'LiabilitiesAndEquity'],
        'is.gross_profit' => ['profit_or_loss', 'GrossProfitLoss'],
        'is.operating_profit' => ['profit_or_loss', 'OperatingProfitLoss'],
        'is.profit_before_zakat' => ['profit_or_loss', 'ProfitLossBeforeZakatAndIncomeTaxContinuingOperations'],
        'is.net_profit' => ['profit_or_loss', 'ProfitLoss'],
        'is.oci_total' => ['oci', 'OtherComprehensiveIncome'],
        'is.total_comprehensive_income' => ['oci', 'ComprehensiveIncome'],
        'cf.net_operating' => ['cash_flows', 'CashFlowsFromUsedInOperatingActivities'],
        'cf.net_investing' => ['cash_flows', 'CashFlowsFromUsedInInvestingActivities'],
        'cf.net_financing' => ['cash_flows', 'CashFlowsFromUsedInFinancingActivities'],
        'cf.closing_cash' => ['cash_flows', 'CashAndCashEquivalents@periodEndLabel'],
    ],
    // Cells the workbook takes from another sheet (its own formula): never written, worked out from that sheet.
    'links' => [
        'oci' => ['ProfitLoss' => ['profit_or_loss', 'ProfitLoss']],
        'cash_flows' => ['ProfitLossBeforeZakatAndIncomeTaxContinuingOperations' => ['profit_or_loss', 'ProfitLossBeforeZakatAndIncomeTaxContinuingOperations']],
    ],

    // Changes in equity: our columns → the workbook's columns (letters of its table), our rows → its elements. The first table
    // of the sheet is the comparative year, the second this year.
    'equity' => [
        'columns' => ['share_capital' => 'G', 'unpaid_capital' => 'G', 'statutory_reserve' => 'J', 'other_reserves' => 'X', 'retained_earnings' => 'L', 'partners_current' => 'N'],
        'rows' => [
            'opening' => 'EquityBalanceAtBeginningOfPeriodBeforeAdjustments',
            'prior_year_adjustments' => 'AdjustmentsInEquityForRestatements',
            'net_profit' => 'ProfitLoss',
            'oci' => 'OtherComprehensiveIncome',
            'capital_increase' => 'IssueOfEquityOtherThanBonusShares',
            'transfer_to_reserve' => 'IncreaseDecreaseThroughTransferToStatutoryReserve',
            'dividends' => 'FinalDividendPaid',
            'other_retained_movements' => 'IncreaseDecreaseThroughTransfersAndOtherChangesEquity',
            'transfer_to_partners_current' => 'IncreaseDecreaseThroughTransfersAndOtherChangesEquity',
            'partners_current_movements' => 'IncreaseDecreaseThroughTransfersAndOtherChangesEquity',
        ],
        'computed' => ['total_comprehensive_income', 'closing'],
        'closing' => 'Equity',
        'total_column' => 'Z',
        'first_column' => 'G',
        'last_column' => 'X',
    ],

    // Answers as the workbook's lists have them.
    'legal_entities' => ['llc' => 'شركة ذات مسئولية محدودة', 'sole_proprietorship' => 'مؤسسة فردية'],
    'opinions' => ['unmodified' => 'رأي غير معدل', 'qualified' => 'رأي متحفظ', 'adverse' => 'رأي معارض', 'disclaimer' => 'الامتناع عن إبداء الرأي'],
    // The ones copied from a filed workbook; the others are checked in iFile's list by the auditor.
    'known_answers' => ['شركة ذات مسئولية محدودة', 'الامتناع عن إبداء الرأي'],
    'yes' => 'نعم',
    'no' => 'لا',
];
