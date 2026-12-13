# Service Inventory — Email and messaging

Generated reference for DeepWiki steering on 2026-12-13. This file is a static inventory generated from the PHP files in `app/Services/`; consumer paths come from a direct class-name scan of production PHP and must be re-verified before refactoring. This section contains 6 services. Wiki pages using this file must transcribe every service row and must not replace named services with “implied” placeholders.

### Email and messaging (6)
- `BulkMessageService` — Resolves a parish-scoped audience (membership statuses, small groups, ministry teams, legacy visitors) into canonical recipients, then drafts and dispatches a message_campaign. Primary consumers: `Clergy/Controllers/Messages.php`.
- `EmailScopeService` — Resolves the effective From identity and SMTP transport for an outbound email based on the hierarchy tier that owns the send. Primary consumers: `Worship/Controllers/ParochialReport.php`, `app/Authentication/ScopedEmail2FA.php`, `app/Authentication/ScopedEmailActivator.php` (+3 more).
- `EmailSettingsService` — Read/save/test scoped email sender configuration for system, organisation, province, diocese and parish tiers. Primary consumers: `app/Controllers/EmailSettingsTrait.php`.
- `GmailOAuthService` — OAuth2 lifecycle for the Gmail API outbound transport: - builds the Google consent URL with a signed, single-use state payload - exchanges the auth code, discovers the authorized mailbox address, and persists. Primary consumers: `app/Controllers/EmailOAuthController.php`, `app/Controllers/EmailSettingsTrait.php`, `app/Libraries/Email/GmailApiEmail.php` (+2 more).
- `MessagingService` — Unified façade for outbound SMS, email, and queued SMS dispatch. Primary consumers: `app/Models/SmsQueueModel.php`, `app/Services/BulkMessageService.php`.
- `SmsService` — — thin wrapper for outbound SMS dispatch. Integrate a real provider (e.g., Twilio) by: 1. Primary consumers: `app/Commands/ProcessSmsQueue.php`, `app/Services/FollowupDispatchService.php`, `app/Services/MessagingService.php`.
