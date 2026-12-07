<?php

/**
 * Clergy invitation email.
 * Required: $token (string), $user (Shield user entity).
 */
$verifyUrl = url_to('verify-magic-link') . '?token=' . rawurlencode($token);
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title><?= esc(lang('Clergy.invitationSubject')) ?></title>
</head>
<body>
    <p><?= esc(lang('Clergy.invitationGreeting')) ?></p>
    <p><?= esc(lang('Clergy.invitationBody')) ?></p>
    <p style="margin: 20px 0;">
        <a href="<?= esc($verifyUrl) ?>" style="display: inline-block; padding: 10px 18px; background-color: #0d6efd; color: #ffffff; text-decoration: none; border-radius: 6px; font-weight: 600;">
            <?= esc(lang('Clergy.invitationAction')) ?>
        </a>
    </p>
    <p style="font-size: 13px; color: #475569; word-break: break-all;">
        <?= esc($verifyUrl) ?>
    </p>
    <p><?= esc(lang('Clergy.invitationExpiry')) ?></p>
</body>
</html>
