<?php

/*
 * The independent auditor's report in English (2026-12-27), the same report as config/auditor_report.php (ISA 700/705/706/570
 * as endorsed in the Kingdom), in the wording of the English version SOCPA publishes. App\Services\Documents\AuditorReportEn
 * builds it. The auditor's own paragraphs (basis, emphasis, other matter, violations) come in English from the report
 * documents page (typed, or translated by the AI and then reviewed).
 *
 * Placeholders: :entity (the Company / the Establishment), :Entity (capitalised), :company (its English name), :period_end
 * («31 December 2025»), :prior_end, :framework, :last_note, :matter, :opinion_word, :gc_note, :losses, :wc_deficit, :net_loss,
 * :governance_body, :filing_end, :meeting_date.
 */
return [
    'title' => "INDEPENDENT AUDITOR'S REPORT",

    'frameworks' => [
        'smes' => 'the International Financial Reporting Standard for Small and Medium-sized Entities that is endorsed in the Kingdom of Saudi Arabia and other standards and pronouncements that are endorsed by the Saudi Organization for Chartered and Professional Accountants (SOCPA)',
        'full' => 'International Financial Reporting Standards that are endorsed in the Kingdom of Saudi Arabia and other standards and pronouncements that are endorsed by the Saudi Organization for Chartered and Professional Accountants (SOCPA)',
    ],
    'framework_short' => ['smes' => 'the IFRS for SMEs', 'full' => 'IFRS'],

    'addressee' => [
        'llc' => ['To the Partners of', ':company'],
        'sole_proprietorship' => ['To the Owner of', ':company'],
    ],
    'entity' => ['llc' => 'the Company', 'sole_proprietorship' => 'the Establishment'],
    'form' => ['llc' => '(A Limited Liability Company)', 'sole_proprietorship' => '(A Sole Proprietorship)'],

    'report_heading' => 'Report on the Audit of the Financial Statements',

    'opinion' => [
        'unmodified' => [
            'heading' => 'Opinion',
            'intro' => 'We have audited the financial statements of :company (the ":short"), which comprise the statement of financial position as at :period_end, and the statement of profit or loss and other comprehensive income, statement of changes in equity and statement of cash flows for the year then ended, and notes (1) to (:last_note) to the financial statements, including material accounting policy information.',
            'opinion' => 'In our opinion, the accompanying financial statements present fairly, in all material respects, the financial position of :entity as at :period_end, and its financial performance and its cash flows for the year then ended in accordance with :framework.',
            'basis_heading' => 'Basis for Opinion',
        ],
        'qualified' => [
            'heading' => 'Qualified Opinion',
            'intro' => 'We have audited the financial statements of :company (the ":short"), which comprise the statement of financial position as at :period_end, and the statement of profit or loss and other comprehensive income, statement of changes in equity and statement of cash flows for the year then ended, and notes (1) to (:last_note) to the financial statements, including material accounting policy information.',
            'opinion' => 'In our opinion, except for the effects of :matter in the Basis for Qualified Opinion section of our report, the accompanying financial statements present fairly, in all material respects, the financial position of :entity as at :period_end, and its financial performance and its cash flows for the year then ended in accordance with :framework.',
            'basis_heading' => 'Basis for Qualified Opinion',
            'opinion_word' => 'our qualified opinion',
        ],
        'adverse' => [
            'heading' => 'Adverse Opinion',
            'intro' => 'We have audited the financial statements of :company (the ":short"), which comprise the statement of financial position as at :period_end, and the statement of profit or loss and other comprehensive income, statement of changes in equity and statement of cash flows for the year then ended, and notes (1) to (:last_note) to the financial statements, including material accounting policy information.',
            'opinion' => 'In our opinion, because of the significance of :matter in the Basis for Adverse Opinion section of our report, the accompanying financial statements do not present fairly the financial position of :entity as at :period_end, and its financial performance and its cash flows for the year then ended in accordance with :framework.',
            'basis_heading' => 'Basis for Adverse Opinion',
            'opinion_word' => 'our adverse opinion',
        ],
        'disclaimer' => [
            'heading' => 'Disclaimer of Opinion',
            'intro' => 'We were engaged to audit the financial statements of :company (the ":short"), which comprise the statement of financial position as at :period_end, and the statement of profit or loss and other comprehensive income, statement of changes in equity and statement of cash flows for the year then ended, and notes (1) to (:last_note) to the financial statements, including material accounting policy information.',
            'opinion' => 'We do not express an opinion on the accompanying financial statements of :entity. Because of the significance of :matter in the Basis for Disclaimer of Opinion section of our report, we have not been able to obtain sufficient appropriate audit evidence to provide a basis for an audit opinion on these financial statements.',
            'basis_heading' => 'Basis for Disclaimer of Opinion',
            'closing' => 'As a result of these matters, we were unable to determine whether any adjustments might have been found necessary in respect of these matters and the elements making up the statement of profit or loss and other comprehensive income, the statement of changes in equity and the statement of cash flows.',
        ],
    ],

    'matter' => ['one' => 'the matter described', 'many' => 'the matters described'],

    'basis' => [
        'unmodified' => 'We conducted our audit in accordance with International Standards on Auditing (ISAs) that are endorsed in the Kingdom of Saudi Arabia. Our responsibilities under those standards are further described in the Auditor\'s Responsibilities for the Audit of the Financial Statements section of our report. We are independent of :entity in accordance with the International Code of Ethics for Professional Accountants (including International Independence Standards) that is endorsed in the Kingdom of Saudi Arabia (the Code) that is relevant to our audit of the financial statements, and we have fulfilled our other ethical responsibilities in accordance with the Code. We believe that the audit evidence we have obtained is sufficient and appropriate to provide a basis for our opinion.',
        'modified' => 'We conducted our audit in accordance with International Standards on Auditing (ISAs) that are endorsed in the Kingdom of Saudi Arabia. Our responsibilities under those standards are further described in the Auditor\'s Responsibilities for the Audit of the Financial Statements section of our report. We are independent of :entity in accordance with the International Code of Ethics for Professional Accountants (including International Independence Standards) that is endorsed in the Kingdom of Saudi Arabia (the Code) that is relevant to our audit of the financial statements, and we have fulfilled our other ethical responsibilities in accordance with the Code. We believe that the audit evidence we have obtained is sufficient and appropriate to provide a basis for :opinion_word.',
    ],

    'going_concern' => [
        'heading' => 'Material Uncertainty Related to Going Concern',
        'losses' => 'has accumulated losses of SAR (:losses) as at :period_end:half',
        'half' => ', exceeding 50% of its capital',
        'wc' => 'its current liabilities exceeded its current assets by SAR (:wc_deficit) as at that date',
        'net_loss' => 'incurred a net loss of SAR (:net_loss) for the year ended :period_end',
        'events' => 'We draw attention to note (:gc_note) to the financial statements, which indicates that :entity :events.',
        'generic' => 'We draw attention to note (:gc_note) to the financial statements, which describes events or conditions relating to the ability of :entity to continue as a going concern.',
        'joiner' => ', and ',
        'conclusion' => 'These conditions indicate that a material uncertainty exists that may cast significant doubt on the ability of :entity to continue as a going concern. Management has described in the note referred to its assessment and the plans and actions it intends to take to address these conditions. The financial statements have been prepared on a going concern basis and do not include any adjustments that might result should :entity be unable to continue its operations. Our opinion is not modified in respect of this matter.',
    ],

    'emphasis' => [
        'heading' => 'Emphasis of Matter',
        'tail' => 'Our opinion is not modified in respect of this matter.',
    ],
    'other_matter' => ['heading' => 'Other Matter'],

    'management' => [
        'heading' => 'Responsibilities of Management for the Financial Statements',
        'heading_governance' => 'Responsibilities of Management and Those Charged with Governance for the Financial Statements',
        'p1' => 'Management is responsible for the preparation and fair presentation of the financial statements in accordance with :framework:law, and for such internal control as management determines is necessary to enable the preparation of financial statements that are free from material misstatement, whether due to fraud or error.',
        'law' => ', and the applicable requirements of the Regulations for Companies and :entity\'s By-laws (Articles of Association)',
        'p2' => 'In preparing the financial statements, management is responsible for assessing the ability of :entity to continue as a going concern, disclosing, as applicable, matters related to going concern and using the going concern basis of accounting unless management either intends to liquidate :entity or to cease operations, or has no realistic alternative but to do so.',
        'governance' => 'Those charged with governance, i.e. :governance_body, are responsible for overseeing the financial reporting process of :entity.',
        'governance_bodies' => ['partners' => 'the Partners', 'managers' => 'the Board of Managers', 'board' => 'the Board of Directors'],
    ],

    'auditor' => [
        'heading' => "Auditor's Responsibilities for the Audit of the Financial Statements",
        'p1' => 'Our objectives are to obtain reasonable assurance about whether the financial statements as a whole are free from material misstatement, whether due to fraud or error, and to issue an auditor\'s report that includes our opinion. Reasonable assurance is a high level of assurance, but is not a guarantee that an audit conducted in accordance with ISAs that are endorsed in the Kingdom of Saudi Arabia will always detect a material misstatement when it exists. Misstatements can arise from fraud or error and are considered material if, individually or in the aggregate, they could reasonably be expected to influence the economic decisions of users taken on the basis of these financial statements.',
        'p2' => 'As part of an audit in accordance with ISAs that are endorsed in the Kingdom of Saudi Arabia, we exercise professional judgment and maintain professional skepticism throughout the audit. We also:',
        'bullets' => [
            'Identify and assess the risks of material misstatement of the financial statements, whether due to fraud or error, design and perform audit procedures responsive to those risks, and obtain audit evidence that is sufficient and appropriate to provide a basis for our opinion. The risk of not detecting a material misstatement resulting from fraud is higher than for one resulting from error, as fraud may involve collusion, forgery, intentional omissions, misrepresentations, or the override of internal control.',
            'Obtain an understanding of internal control relevant to the audit in order to design audit procedures that are appropriate in the circumstances, but not for the purpose of expressing an opinion on the effectiveness of :entity\'s internal control.',
            'Evaluate the appropriateness of accounting policies used and the reasonableness of accounting estimates and related disclosures made by management.',
            'Conclude on the appropriateness of management\'s use of the going concern basis of accounting and, based on the audit evidence obtained, whether a material uncertainty exists related to events or conditions that may cast significant doubt on the ability of :entity to continue as a going concern. If we conclude that a material uncertainty exists, we are required to draw attention in our auditor\'s report to the related disclosures in the financial statements or, if such disclosures are inadequate, to modify our opinion. Our conclusions are based on the audit evidence obtained up to the date of our auditor\'s report. However, future events or conditions may cause :entity to cease to continue as a going concern.',
            'Evaluate the overall presentation, structure and content of the financial statements, including the disclosures, and whether the financial statements represent the underlying transactions and events in a manner that achieves fair presentation.',
        ],
        'communication' => 'We communicate with those charged with governance regarding, among other matters, the planned scope and timing of the audit and significant audit findings, including any significant deficiencies in internal control that we identify during our audit.',
        'disclaimer' => [
            'Our responsibility is to conduct an audit of the financial statements of :entity in accordance with International Standards on Auditing that are endorsed in the Kingdom of Saudi Arabia and to issue an auditor\'s report. However, because of the matters described in the Basis for Disclaimer of Opinion section of our report, we were not able to obtain sufficient appropriate audit evidence to provide a basis for an audit opinion on these financial statements.',
            'We are independent of :entity in accordance with the International Code of Ethics for Professional Accountants (including International Independence Standards) that is endorsed in the Kingdom of Saudi Arabia that is relevant to our audit of the financial statements, and we have fulfilled our other ethical responsibilities in accordance with the Code.',
        ],
    ],

    'legal' => [
        'heading' => 'Report on Other Legal and Regulatory Requirements',
        'none' => 'Article (20) of the Regulations for Companies requires the auditor to include in the report any violations of the provisions of the Regulations or of the Company\'s By-laws that came to the auditor\'s attention. During our audit of the financial statements, :besidesnothing has come to our attention that causes us to believe that :company has committed any violation of the provisions of the Regulations for Companies or of its By-laws for the year ended :period_end.',
        'some' => 'Article (20) of the Regulations for Companies requires the auditor to include in the report any violations of the provisions of the Regulations or of the Company\'s By-laws that came to the auditor\'s attention. During our audit of the financial statements, :besidesthe following violations by :company of the provisions of the Regulations for Companies came to our attention for the year ended :period_end:',
        'besides' => 'in addition to the violations that had a material effect on the financial statements and led to the modification of our opinion in the Basis for Adverse Opinion section, ',
        'violations' => [
            'late_filing' => 'The financial statements for the period ended :filing_end were not filed with the Saudi Business Center within the statutory period, which is a violation of the Regulations for Companies; this violation did not have a material effect on the financial statements.',
            'late_meeting' => 'The Partners of :entity held a meeting on (:meeting_date) at which they resolved to continue the operations of :entity and to provide it with financial support; this meeting was not held within the period set by the Regulations for Companies applicable in the Kingdom of Saudi Arabia.',
            'articles_not_amended' => ':Entity has not provided evidence that it completed the amendment of its Articles of Association to conform with the new Regulations for Companies by the date of our report, after the expiry on 18 January 2025 of the statutory period granted to existing companies, as announced by the Ministry of Commerce under Royal Decree No. M/132 dated 1/12/1443H. This is a violation of the statutory requirements for existing companies to conform with the new Regulations for Companies.',
        ],
    ],

    'signature' => ['for' => 'For', 'partner' => 'Certified Public Accountant', 'license' => 'License No.', 'date' => 'Date', 'city' => 'City'],
];
