<?php

/**
 * Authentication strings — English
 *
 * Overrides / extends Shield's vendor/codeigniter4/shield/src/Language/en/Auth.php.
 * CI4 merges app-level files on top of vendor files — only define keys you need to
 * add or override.
 */
return [
    // -------------------------------------------------------------------------
    // Login page
    // -------------------------------------------------------------------------
    'login'               => 'Login',
    'accountInactive'     => 'Your account is inactive. Please contact an administrator.',
    'accountBanned'       => 'Your account is not permitted to access this site. Please contact an administrator.',
    'loginHeading'        => 'Welcome back',
    'loginSubheading'     => 'Sign in to your account',
    'loginEmail'          => 'Email address',
    'loginPassword'       => 'Password',
    'loginRemember'       => 'Remember me',
    'loginButton'         => 'Sign in',
    'loginForgot'         => 'Forgot your password?',
    'showPassword'        => 'Show password',
    'hidePassword'        => 'Hide password',
    'haveAccount'         => 'Already have an account?',
    'noAccount'           => "Don't have an account?",

    // -------------------------------------------------------------------------
    // Register page
    // -------------------------------------------------------------------------
    'register'            => 'Register',
    'registerHeading'     => 'Create an account',
    'registerEmail'       => 'Email address',
    'registerPassword'    => 'Password',
    'registerPassConfirm' => 'Confirm password',
    'registerButton'      => 'Create account',

    // -------------------------------------------------------------------------
    // Password reset
    // -------------------------------------------------------------------------
    'forgotPassword'      => 'Forgot Password',
    'forgotHeading'       => 'Reset your password',
    'forgotSubheading'    => "Enter your email and we'll send you a reset link.",
    'forgotEmail'         => 'Email address',
    'forgotButton'        => 'Send reset link',
    'forgotSuccess'       => 'If that email is registered, a reset link has been sent.',

    'resetPassword'       => 'Reset Password',
    'resetHeading'        => 'Set a new password',
    'resetNewPassword'    => 'New password',
    'resetConfirmPass'    => 'Confirm new password',
    'resetButton'         => 'Update password',
    'resetSuccess'        => 'Your password has been updated. Please log in.',
    'setPasswordTitle'    => 'Set Your Password',
    'setPasswordDescription' => 'Your account requires a password before you can continue.',
    'setPasswordButton'   => 'Set Password & Continue',

    // -------------------------------------------------------------------------
    // Email verification
    // -------------------------------------------------------------------------
    'verifyEmail'         => 'Verify Email',
    'verifyHeading'       => 'Check your inbox',
    'verifySubheading'    => 'We sent a verification link to your email address.',
    'verifyResend'        => 'Resend verification email',

    // -------------------------------------------------------------------------
    // Pending approval
    // -------------------------------------------------------------------------
    'pendingTitle'             => 'Awaiting Approval',
    'pendingHeading'          => 'Account pending review',
    'pendingBody'             => 'Your registration has been received and is awaiting approval by an administrator.',
    'pendingDiocesanHeading'  => 'Account Pending Diocesan Approval',
    'pendingDiocesanBody'     => 'Your email is confirmed and your profile is complete. A diocesan administrator must now review and assign your role.',
    'pendingLogout'           => 'Sign out',

    // -------------------------------------------------------------------------
    // Errors
    // -------------------------------------------------------------------------
    'badAttempt'          => 'Unable to log in. Please check your credentials.',
    // Keep these identical to 'badAttempt' — distinct failure reasons reveal
    // whether an email is registered (user enumeration).
    'invalidPassword'     => 'Unable to log in. Please check your credentials.',
    'notActivated'        => 'Unable to log in. Please check your credentials.',
    'tooManyRequests'     => 'Too many login attempts. Please wait before trying again.',
    'invalidToken'        => 'Invalid or expired token.',

    // -------------------------------------------------------------------------
    // Keys mirroring Shield's vendor Auth.php (used by login.php / register.php)
    // -------------------------------------------------------------------------
    'email'               => 'Email Address',
    'password'            => 'Password',
    'passwordConfirm'     => 'Password (again)',
    'needAccount'         => 'Need an account?',
    'rememberMe'          => 'Remember me?',
    'useMagicLink'        => 'Use a Login Link',
    'successLogout'       => 'You have successfully logged out.',
    'backToLogin'         => 'Back to Login',
    'registerSuccess'     => 'Welcome aboard!',
    'registerDisabled'    => 'Registration is not currently allowed.',
    'registrationEmailUnavailable' => 'Registration could not be completed. If this email is already registered, please use the login page.',

    // -------------------------------------------------------------------------
    // Register page — additional keys
    // -------------------------------------------------------------------------
    'registerSubheading'  => 'Register with your parish. You will confirm your email, complete your profile, and then await parish review.',
    'chooseProvince'      => 'Choose province',
    'province'            => 'Province',
    'chooseParish'            => 'Choose parish',
    'parish'                  => 'Parish',
    'parishSelectionRequired' => 'Please choose a valid parish from the list.',
    'parishSearchPlaceholder' => 'Search by parish name, city, state, diocese, or UEID',
    'parishSearchHelp'        => 'Type at least 2 characters to search by parish name, city, state, or diocese. Numeric and UEID searches require at least 3 digits.',
    'parishFilterDiocese'     => 'Filter by diocese (optional)',
    'parishAllDioceses'       => 'All dioceses',
    'dioceseSearchPlaceholder' => 'All dioceses — type to filter',
    'dioceseSelectedLabel'    => 'Selected diocese',
    'dioceseNoResults'        => 'No matching dioceses found.',
    'parishDiocesePrefix'     => 'Diocese',
    'parishProvincePrefix'    => 'Province',
    'parishChange'            => 'Change',
    'parishSelectedLabel'     => 'Selected parish',
    'parishSearching'         => 'Searching parishes…',
    'parishNoResults'         => 'No matching parishes found. Try another spelling, city, state, or diocese.',
    'parishTypeMore'          => 'Type at least 2 characters to search, or choose a diocese above.',
    'parishTypeMoreDigits'    => 'Type at least 3 digits for a numeric or UEID search, or choose a diocese above.',
    'parishShowingTruncated'  => 'Showing {shown} of {total} matches — add your city, state, or diocese to narrow results.',
    'parishSearchError'       => 'Could not load parishes right now. Please try again.',
    'parishRateLimited'       => 'Too many searches. Please wait a moment and try again.',
    'interfaceLanguage'   => 'Interface language',
    'preferredLanguage'   => 'Preferred language',
    'chooseLanguage'      => 'Choose language',
    'languageEnglish'     => 'English',
    'languageSpanish'     => 'Spanish',
    'languageFrench'      => 'French',
    'verifyDeviceTitle'   => 'Verify Device',
    'verifyNewDeviceHeading' => 'Verify New Device',
    'verifyCodeIntro'     => 'We sent a 6-digit verification code to your email. Enter it below to continue this session.',
    'verifyCodeExpired'   => 'Your previous code has expired. Request a new code below.',
    'verifyCodeExpiresIn' => 'Code expires in about {0} minute(s).',
    'verificationCode'    => 'Verification code',
    'verifyDeviceButton'  => 'Verify Device',
    'resendCode'          => 'Resend Code',
    'logoutLink'          => 'Log out',

    // Device verification flow
    'verifyCodeMalformed'    => 'Enter the 6-digit verification code.',
    'verifyCodeExpiredRetry' => 'Verification code expired. Request a new code.',
    'verifyCodeLockedOut'    => 'Too many failed attempts. The verification code was invalidated — please request a new one.',
    'verifyCodeInvalid'      => 'Invalid verification code. Please try again.',
    'deviceVerifiedSuccess'  => 'Device verified successfully.',
    'verifyResendCooldown'   => 'Please wait {0} seconds before requesting another code.',
    'verifyResendSent'       => 'A new verification code was sent to your email.',
    'verifyEmailFailed'      => 'We could not send the verification code email. Use "Resend Code" to try again.',

    // Device verification email
    'deviceVerifyEmailSubject'    => 'Verify New Device Login - ekklesiaONLINE',
    'deviceVerifyEmailIntro'      => 'A login was detected from a new device on your ekklesiaONLINE account. To continue this session, enter this verification code:',
    'deviceVerifyEmailCodeExpiry' => 'This code expires in {0} minutes.',
    'deviceVerifyEmailTime'       => 'Time:',
    'deviceVerifyEmailIp'         => 'IP Address:',
    'deviceVerifyEmailDevice'     => 'Browser / Device:',
    'deviceVerifyEmailConfirm'    => 'If this was you, complete verification to continue.',
    'deviceVerifyEmailNotYou'     => 'If you did not log in from this device, please <strong>change your password immediately</strong> and contact your parish administrator.',

    // Trusted devices (Security page)
    'trustedDevicesTitle'        => 'Trusted Devices',
    'trustedDevicesIntro'        => 'Devices you have verified can sign in without an email code until they expire or are revoked.',
    'trustedDevicesActiveCount'  => '{0} trusted device(s) active',
    'thisDeviceTrusted'          => 'This device is trusted',
    'thisDeviceNotTrusted'       => 'This device is not trusted',
    'manageTrustedDevices'       => 'Manage security & devices',
    'noTrustedDevices'           => 'No trusted devices yet. After verifying a new device it will appear here.',
    'deviceColumn'               => 'Device',
    'lastIpColumn'               => 'Last IP',
    'firstSeenColumn'            => 'First seen',
    'lastSeenColumn'             => 'Last seen',
    'expiresColumn'              => 'Expires',
    'thisDevice'                 => 'This device',
    'unknownDevice'              => 'Unknown device',
    'revokeDevice'               => 'Revoke',
    'revokeOtherDevices'         => 'Revoke all other devices',
    'forgetThisDevice'           => 'Forget this device',
    'confirmRevokeDevice'        => 'Revoke this trusted device? It will be asked to verify on next sign-in.',
    'confirmRevokeOtherDevices'  => 'Revoke all other trusted devices? They will be asked to verify on next sign-in.',
    'confirmForgetDevice'        => 'Forget this device? Your next sign-in from this browser will require verification.',
    'trustedDeviceRevoked'       => 'Trusted device revoked.',
    'trustedDevicesRevokedCount' => '{0} trusted device(s) revoked.',
    'trustedDeviceNotFound'      => 'Trusted device not found or already revoked.',
    'trustedDeviceForgotten'     => 'This device will be asked to verify on your next sign-in.',

    // Pending-registration admin notification email
    'registrationPendingSubject' => 'New registration awaiting parish review',
    'registrationPendingBody'    => "A new user registration is awaiting review.\n\nParish: {0}\nApplicant: {1}\nEmail: {2}\n\nAction needed: review this registration on the People page under Pending Registrations.\nRequest ID: #{3}\nReview: {4}",
    'registrationPendingUnknown' => 'Unknown',
    'registrationPendingNoName'  => 'Name not provided',
    'registrationOversightSubject' => 'Diocesan oversight: pending parish registrations',
    'registrationOversightBody' => "Diocesan oversight summary (no applicant details):\n\nParish: {0}\nPending registrations: {1}\n\nView diocesan dashboard: {2}",
    'registrationOversightNoModeratorsBody' => "Diocesan oversight alert: a parish without active local moderators has pending registrations.\n\nParish: {0}\nPending registrations: {1}\n\nPlease assign or contact a parish administrator or clergy-in-charge.\nDiocesan dashboard: {2}",
    'registrationConsultationSubject' => 'Diocesan consultation requested: parish registration',
    'registrationConsultationBody' => "Advisory consultation requested by a parish moderator. The registration remains in the parish queue.\n\nParish: {0}\nApplicant(s): {1}\nModerator note: {2}\n\nDiocesan dashboard: {3}",

    // Portal access invitation email
    'portalInviteSubject'      => 'Portal Access Invitation - ekklesiaONLINE',
    'portalInviteIntro'        => 'Your portal access invitation was created.',
    'portalInvitePasswordNote' => 'For security, you must set your password before full access is enabled.',
    'portalInviteGoTo'         => 'Go to:',

    // Password-changed notification email
    'passwordChangedSubject' => 'Your password was changed - ekklesiaONLINE',
    'passwordChangedIntro'   => 'The password for your ekklesiaONLINE account was changed.',
    'passwordChangedAt'      => 'Time:',
    'passwordChangedNotYou'  => 'If you did not make this change, please <strong>change your password immediately</strong> and contact your parish administrator.',
    'registerClergyNotice'   => 'This form is for parish newcomers and lay members. Ordained clergy should request a clergy portal invitation from their Diocesan Office.',
    'portalBadge'            => 'Portal',
    'registerBadge'          => 'New Member',
    'registerStep1'          => '1. Parish & Account',
    'registerStep2'          => '2. Confirm Email',
    'registerStep3'          => '3. Parish Review',
    'magicLinkBadge'         => 'Login Link',
    'magicLinkSubheading'    => "Enter your email address and we'll send you a one-time sign-in link.",
    'magicLinkSendButton'    => 'Send login link',
    'securityBadge'          => 'Security',
    'pendingBadge'           => 'Pending',
    'twoFactorBadge'         => '2FA',
    'verifyBadge'            => 'Verify',
];
