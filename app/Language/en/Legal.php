<?php

return [
    'privacyTitle'       => 'Privacy Policy',
    'termsTitle'         => 'Terms of Service',
    'privacyLastUpdated' => 'Last updated: December 3, 2026',
    'termsLastUpdated'   => 'Last updated: December 3, 2026',
    'backHome'           => 'Home',
    'contactTitle'       => 'Contact',
    'contactBody'        => 'Questions about this document may be sent to',

    'privacyIntro' => 'This Privacy Policy explains how EkklesiaONLINE processes personal information when parishes, dioceses, provinces, clergy, administrators, members, visitors, volunteers, and other authorized users use the platform.',

    'privacyScopeTitle' => '1. Scope and roles',
    'privacyScopeP1'    => 'EkklesiaONLINE is a multi-tenant church management platform. It provides tools for parish and diocesan administration, membership and household records, visitor follow-up, sacramental records, attendance, worship planning, events, volunteer coordination, finance recordkeeping, communications, and governance workflows.',
    'privacyScopeP2'    => 'The parish, diocese, province, or other church organization that uses EkklesiaONLINE generally determines why and how its ministry data is processed. In that context, EkklesiaONLINE acts as a service provider or processor. For platform authentication, security, and operational telemetry, EkklesiaONLINE may act as an independent controller. For questions about a specific church record, contact the relevant parish or diocese first.',

    'privacyDataTitle' => '2. Information we process',
    'privacyDataP1'    => 'The exact information processed depends on how each church organization configures and uses the service. The platform may process the following categories of information:',
    'privacyDataLiAccount'       => 'Account and security information, such as names, email addresses, authentication identifiers, password hashes, two-factor or device-verification data, session records, interface language, and access permissions.',
    'privacyDataLiPeople'        => 'People, membership, and household information, such as contact details, family relationships, parish affiliation, membership status, visitor or regular-attender lifecycle information, and pastoral follow-up records.',
    'privacyDataLiSacramental'   => 'Sacramental, clergy, and governance information, such as baptism and confirmation records, ordination and office records, canonical standing, leadership positions, approvals, and related audit history.',
    'privacyDataLiParticipation' => 'Participation information, such as service attendance, event registrations, volunteer assignments, worship plans, small-group participation, and ministry scheduling.',
    'privacyDataLiFinance'       => 'Finance and stewardship information, such as donations, pledges, funds, accounts, expenses, giving statements, receipts, internal-control metadata, and finance audit references.',
    'privacyDataLiOperations'    => 'Operational information, such as uploaded files, email settings, application preferences, IP addresses, device and browser metadata, audit logs, troubleshooting records, and security events.',

    'privacyUseTitle' => '3. How information is used',
    'privacyUseP1'    => 'Personal information is used only as needed to provide, secure, maintain, and improve the service, including to:',
    'privacyUseLiAccess'        => 'Create and authenticate accounts, enforce scoped permissions, maintain tenancy boundaries, and provide role-appropriate access.',
    'privacyUseLiMinistry'      => 'Support membership, household, visitor, sacramental, attendance, event, volunteer, worship, and governance administration.',
    'privacyUseLiFinance'       => 'Support donation, pledge, expense, receipt, statement, reporting, and internal-control workflows.',
    'privacyUseLiCommunication' => 'Send transactional email, activation and security notices, ministry follow-up communications, and service-related administrative messages.',
    'privacyUseLiSecurity'      => 'Detect fraud and abuse, protect accounts and church data, investigate security events, enforce session and device controls, and maintain audit trails.',
    'privacyUseLiOperations'    => 'Operate, troubleshoot, back up, test, and improve the service and comply with applicable legal, tax, audit, safeguarding, or canonical-record obligations.',

    'privacyGoogleTitle' => '4. Google OAuth and the Gmail API',
    'privacyGoogleP1'    => 'An authorized administrator may optionally connect a Google account so that EkklesiaONLINE can send outbound email through the Gmail API. When that connection is authorized:',
    'privacyGoogleLiScopes' => 'EkklesiaONLINE requests the openid, email, and gmail.send scopes. It receives basic Google account identity information, including the connected account email address, and a refresh token for the authorized connection.',
    'privacyGoogleLiSend'   => 'The Gmail API is used only to send outbound email requested through EkklesiaONLINE, such as activation, security, ministry follow-up, or administrative messages.',
    'privacyGoogleLiNoRead' => 'EkklesiaONLINE does not read, scan, index, or analyze the contents of the connected Gmail mailbox.',
    'privacyGoogleLiTokens' => 'Only the refresh token is persisted. It is stored encrypted. Short-lived access tokens are used operationally and are not stored as persistent application credentials.',
    'privacyGoogleLiRevoke' => 'The connection can be disconnected in EkklesiaONLINE or revoked from the Google account permissions page. Revoking access prevents further Gmail API sending until the account is reconnected.',
    'privacyGoogleP2'       => 'Google acts as an independent service provider for its own services. Use of a Google account and the Gmail API is also governed by Google\'s Terms of Service and Privacy Policy.',

    'privacySharingTitle' => '5. How information is shared',
    'privacySharingP1'    => 'EkklesiaONLINE does not sell personal information. Personal information may be disclosed only in limited circumstances, including:',
    'privacySharingLiAuthorized'   => 'To authorized users within the applicable parish, deanery, diocese, province, or system scope, according to their assigned role and permissions.',
    'privacySharingLiProviders'    => 'To hosting, database, email, infrastructure, security, monitoring, backup, and support service providers that process information on our behalf under appropriate safeguards.',
    'privacySharingLiIntegrations' => 'To integration providers, such as Google, when an administrator expressly enables or uses the relevant integration.',
    'privacySharingLiLegal'        => 'When required by law, court order, safeguarding obligation, or a good-faith need to protect rights, security, people, or the service.',
    'privacySharingLiAggregate'    => 'In aggregated or de-identified form that does not reasonably identify an individual, for service operations, reporting, or improvement.',
    'privacySharingP2'             => 'Church organizations remain responsible for disclosures they make through their own use of the platform, including exports, reports, email messages, and access grants.',

    'privacySecurityRetentionTitle' => '6. Security and retention',
    'privacySecurityRetentionP1'    => 'EkklesiaONLINE uses administrative, technical, and organizational safeguards designed for the sensitivity of church data. These measures include scoped authorization, authentication controls, session and device protections, audit logging, encryption in transit, encrypted storage of sensitive integration credentials, and least-privilege operational access. No method of transmission or storage is completely secure.',
    'privacySecurityRetentionP2'    => 'Information is retained for as long as needed to provide the service, satisfy the instructions of the relevant church organization, maintain canonical or civil records, resolve disputes, enforce agreements, protect security, or comply with legal obligations. Deletion from active systems may be delayed where backups, legal holds, audit requirements, or independent archival obligations apply.',

    'privacyRightsTitle' => '7. Privacy rights and choices',
    'privacyRightsP1'    => 'Depending on applicable law, individuals may have rights regarding their personal information. Requests about church-managed records should normally be directed to the parish, diocese, or organization that maintains the record. EkklesiaONLINE can assist the organization with authenticated requests as appropriate. Rights may include:',
    'privacyRightsLiAccess'        => 'Requesting access, correction, deletion, restriction, portability, or objection to certain processing, subject to legal and canonical-record limitations.',
    'privacyRightsLiGoogle'        => 'Disconnecting Google integrations or revoking Google access at any time.',
    'privacyRightsLiCommunication' => 'Choosing not to receive optional communications. Security, account, and legally required transactional messages may still be sent.',
    'privacyRightsP2'              => 'Rights are not absolute. We may need to verify identity and authority before acting, and some information must be retained where another legal, safeguarding, financial, audit, or canonical-record obligation applies.',

    'privacyMinorsTitle' => '8. Children and youth records',
    'privacyMinorsP1'    => 'EkklesiaONLINE is not directed to children for self-service account creation. Church organizations may record household, baptism, attendance, formation, or youth-ministry information about minors as part of their canonical and pastoral records. Parents, guardians, and church organizations are responsible for providing required notices, obtaining required permissions, and limiting access to those records.',

    'privacyTransfersTitle' => '9. International processing',
    'privacyTransfersP1'    => 'Information may be processed in the country where the service, hosting provider, church organization, or integration provider operates. Where required, appropriate safeguards are used for cross-border processing. By using the service, users understand that information may be processed outside their own jurisdiction, subject to applicable law.',

    'privacyChangesContactTitle' => '10. Changes and contact',
    'privacyChangesContactP1'    => 'This Privacy Policy may be updated from time to time. The updated version is effective when posted unless a later date is stated. Material changes may also be communicated through the service or by email when appropriate.',
    'privacyChangesContactP2'    => 'For privacy questions about this platform, contact privacy@ekklessia.online. For questions about a specific parish, membership, sacramental, donation, or pastoral record, contact the church organization that maintains that record.',

    'termsIntro' => 'These Terms of Service govern access to and use of EkklesiaONLINE. They are intended to complement, not replace, any written agreement between EkklesiaONLINE and a church organization.',

    'termsAgreementTitle' => '1. Agreement and service description',
    'termsAgreementP1'    => 'EkklesiaONLINE provides a hosted multi-tenant platform for parish, diocesan, provincial, clergy, member, ministry, finance, communication, and governance administration. By accessing or using the service, you agree to these Terms. If you use the service on behalf of a parish, diocese, province, or other organization, you represent that you are authorized to act for that organization.',
    'termsAgreementP2'    => 'If a written subscription, data-processing, or service agreement conflicts with these Terms, the written agreement controls for the conflicting subject matter.',

    'termsResponsibilitiesTitle' => '2. Church and user responsibilities',
    'termsResponsibilitiesP1'    => 'The service is an administrative tool. It does not replace pastoral judgment, canonical interpretation, accounting review, safeguarding practice, or legal compliance. Each church organization and user is responsible for:',
    'termsResponsibilitiesLiAuthority'   => 'Having lawful authority, consent, or another valid basis for the personal information and content entered into the service.',
    'termsResponsibilitiesLiAccuracy'    => 'The accuracy, completeness, currency, and appropriate use of records, reports, statements, and communications.',
    'termsResponsibilitiesLiCredentials' => 'Maintaining the confidentiality of account credentials and completing required activation, verification, and device-security steps.',
    'termsResponsibilitiesLiRoles'       => 'Configuring roles, permissions, offices, delegations, scopes, and tenant access carefully and removing access promptly when it is no longer needed.',
    'termsResponsibilitiesLiReview'      => 'Reviewing financial statements, receipts, sacramental records, canonical records, reports, exports, and automated workflows before relying on or distributing them.',
    'termsResponsibilitiesLiLaw'         => 'Complying with applicable civil, tax, employment, safeguarding, privacy, canonical, and record-retention obligations.',

    'termsAccountsTitle' => '3. Accounts, authority, and scoped access',
    'termsAccountsP1'    => 'Access may be scoped to a system, province, diocese, deanery, parish, household, or personal context. Actions taken through an account are attributed to that account and, where applicable, to the organization that authorized the account. Church organizations are responsible for their administrators and users.',
    'termsAccountsP2'    => 'You must promptly report suspected unauthorized access or credential compromise. EkklesiaONLINE may suspend or restrict access when reasonably necessary to protect people, data, tenants, or the service.',

    'termsAcceptableUseTitle' => '4. Acceptable use',
    'termsAcceptableUseP1'    => 'You may use the service only for lawful and authorized ministry and administrative purposes. You must not:',
    'termsAcceptableUseLiUnlawful'    => 'Use the service for unlawful, harmful, deceptive, discriminatory, harassing, or infringing activity.',
    'termsAcceptableUseLiAccess'      => 'Access or attempt to access another tenant, account, record, or scope without authorization.',
    'termsAcceptableUseLiInterference'=> 'Probe, scan, overload, disrupt, or interfere with the service, its security controls, or its infrastructure.',
    'termsAcceptableUseLiMalware'     => 'Upload malware, malicious scripts, or content designed to compromise confidentiality, integrity, or availability.',
    'termsAcceptableUseLiReverse'     => 'Reverse engineer or copy the service except where such restriction is prohibited by law.',
    'termsAcceptableUseLiEmail'       => 'Use messaging or email features to send spam, unlawful bulk communications, or content without an appropriate recipient relationship or legal basis.',

    'termsDataTitle' => '5. Data protection and customer content',
    'termsDataP1'    => 'The Privacy Policy forms part of these Terms. As between the parties, each church organization retains responsibility for the ministry, membership, sacramental, financial, and governance content it enters into the service. The organization grants EkklesiaONLINE the rights needed to host, process, transmit, display, back up, and secure that content solely to provide and improve the service.',
    'termsDataP2'    => 'EkklesiaONLINE does not sell personal information. Each party must comply with applicable data-protection law. Instructions about access, correction, deletion, export, or retention of church-managed records should be coordinated through the relevant church organization.',

    'termsGoogleTitle' => '6. Google OAuth and connected services',
    'termsGoogleP1'    => 'A church organization or authorized administrator may choose to connect Google OAuth for Gmail API sending. The connection is optional and may be disconnected at any time. Google\'s services, availability, terms, privacy practices, API limits, and verification requirements are controlled by Google.',
    'termsGoogleP2'    => 'EkklesiaONLINE is not responsible for changes, outages, suspensions, verification decisions, or other actions of Google or another third-party provider. Administrators must keep connected accounts authorized and must disconnect them when they should no longer send for a scope.',

    'termsRecordsTitle' => '7. Ministry, sacramental, financial, and compliance records',
    'termsRecordsP1'    => 'EkklesiaONLINE does not determine membership, ordination, canonical standing, sacramental validity, employment status, tax deductibility, accounting treatment, or legal compliance. The relevant church organization, clergy, officers, treasurers, auditors, and professional advisers remain responsible for those determinations.',
    'termsRecordsP2'    => 'Reports, statements, receipts, workflows, and system-generated suggestions must be reviewed before use. Nothing in the service constitutes legal, accounting, tax, financial, employment, safeguarding, or canonical advice.',

    'termsAvailabilityTitle' => '8. Availability, security, and service changes',
    'termsAvailabilityP1'    => 'EkklesiaONLINE uses commercially reasonable efforts to operate and protect the service, but uninterrupted or error-free operation is not guaranteed. Maintenance, security events, internet failures, third-party provider issues, or circumstances outside reasonable control may affect availability.',
    'termsAvailabilityP2'    => 'Features may be added, changed, or removed to improve security, compliance, performance, or usability. Users are responsible for maintaining current browsers, using strong credentials, completing verification controls, and keeping their own backup or export practices where required by their obligations.',

    'termsIpTerminationTitle' => '9. Intellectual property, suspension, and termination',
    'termsIpTerminationP1'    => 'EkklesiaONLINE and its licensors retain all rights in the platform, software, interfaces, documentation, and service improvements, excluding customer content. Church organizations retain responsibility for and ownership of their content, subject to the limited rights needed to operate the service.',
    'termsIpTerminationP2'    => 'Access may be suspended or terminated for security risk, unlawful conduct, breach, nonpayment under an applicable agreement, or protection of other tenants. After termination, export, deletion, and retention are handled according to the applicable agreement, church instructions, legal obligations, and operational backup cycles.',

    'termsLiabilityLawTitle' => '10. Disclaimers, liability, governing law, and changes',
    'termsLiabilityLawP1'    => 'To the maximum extent permitted by law, the service is provided on an as-is and as-available basis, without warranties of uninterrupted operation, fitness for a particular purpose, or error-free records. EkklesiaONLINE is not liable for indirect, incidental, consequential, special, exemplary, or punitive damages, or for loss of profits, goodwill, data, or ministry opportunity.',
    'termsLiabilityLawP2'    => 'To the maximum extent permitted by law, aggregate liability arising from the service is limited to the amount paid for the service during the twelve months before the event giving rise to the claim. Some jurisdictions do not allow certain limitations, so parts of this section may not apply.',
    'termsLiabilityLawP3'    => 'Unless a written agreement states otherwise, these Terms are governed by the laws of the jurisdiction in which the operator of EkklesiaONLINE is organized, without regard to conflict-of-laws rules. These Terms may be updated from time to time, and the posted version is effective when published unless a later date is stated. Questions may be sent to privacy@ekklessia.online.',
];
