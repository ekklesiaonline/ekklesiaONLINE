<?php

declare(strict_types=1);

namespace Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Config\Auth;

final class LoginViewTest extends CIUnitTestCase
{
    public function testAuthConfigUsesApplicationLoginView(): void
    {
        $this->assertSame('\App\Views\auth\login', (new Auth())->views['login']);
    }

    public function testLoginViewPreservesShieldFeaturesAndUsesAuthLayout(): void
    {
        $view = file_get_contents(APPPATH . 'Views/auth/login.php');

        $this->assertIsString($view);
        $this->assertStringContainsString("config('Auth')->views['layout']", $view);
        $this->assertStringContainsString('csrf_field()', $view);
        $this->assertStringContainsString("url_to('login')", $view);
        $this->assertStringContainsString("setting('Auth.sessionConfig')['allowRemembering']", $view);
        $this->assertStringContainsString("setting('Auth.allowMagicLinkLogins')", $view);
        $this->assertStringContainsString("url_to('magic-link')", $view);
        $this->assertStringContainsString("setting('Auth.allowRegistration')", $view);
        $this->assertStringContainsString("url_to('register')", $view);
    }

    public function testLoginViewEscapesMessagesAndIncludesPasswordVisibilityToggle(): void
    {
        $view = file_get_contents(APPPATH . 'Views/auth/login.php');

        $this->assertIsString($view);
        $this->assertStringContainsString("esc((string) session('error'))", $view);
        $this->assertStringContainsString('esc((string) $error)', $view);
        $this->assertStringContainsString("esc((string) session('message'))", $view);
        $this->assertStringContainsString('id="passwordVisibilityToggle"', $view);
        $this->assertStringContainsString("passwordInput.type = showing ? 'password' : 'text'", $view);
        $this->assertStringContainsString("lang('Auth.showPassword')", $view);
        $this->assertStringContainsString("lang('Auth.hidePassword')", $view);
    }

    public function testPasswordVisibilityLabelsExistForSupportedLocales(): void
    {
        foreach (['en', 'es', 'fr'] as $locale) {
            $messages = require APPPATH . 'Language/' . $locale . '/Auth.php';

            $this->assertNotEmpty($messages['showPassword'] ?? null);
            $this->assertNotEmpty($messages['hidePassword'] ?? null);
        }
    }

    public function testAuthConfigUsesApplicationMagicLinkViews(): void
    {
        $views = (new Auth())->views;

        $this->assertSame('\App\Views\auth\magic_link_form', $views['magic-link-login']);
        $this->assertSame('\App\Views\auth\magic_link_message', $views['magic-link-message']);
    }

    public function testMagicLinkViewsFollowProposalBContractAndEscapeOutput(): void
    {
        $form = file_get_contents(APPPATH . 'Views/auth/magic_link_form.php');
        $message = file_get_contents(APPPATH . 'Views/auth/magic_link_message.php');

        $this->assertIsString($form);
        $this->assertIsString($message);

        foreach (['magic_link_form.php' => $form, 'magic_link_message.php' => $message] as $name => $view) {
            $this->assertStringContainsString("config('Auth')->views['layout']", $view, $name);
            $this->assertStringContainsString('auth-card-public', $view, $name);
            $this->assertStringContainsString('auth-brand-bar', $view, $name);
            $this->assertStringContainsString("url_to('login')", $view, $name);
            $this->assertStringNotContainsString('badge bg-', $view, $name);
            $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $view, $name);
            $this->assertDoesNotMatchRegularExpression('/\sonclick\s*=/i', $view, $name);
        }

        $this->assertStringContainsString('csrf_field()', $form);
        $this->assertStringContainsString("url_to('magic-link')", $form);
        $this->assertStringContainsString('inputmode="email"', $form);
        $this->assertStringContainsString('autocomplete="email"', $form);
        $this->assertStringContainsString("esc((string) session('error'))", $form);
        $this->assertStringContainsString('esc((string) $error)', $form);
        $this->assertStringContainsString("esc((string) session('message'))", $form);

        $this->assertStringContainsString("lang('Auth.checkYourEmail')", $message);
        $this->assertStringContainsString("lang('Auth.magicLinkDetails'", $message);
    }

    public function testAuthConfigUsesApplicationActionViewsAndSidebarBrandLogo(): void
    {
        $views = (new Auth())->views;

        $this->assertSame('\App\Views\auth\email_2fa_show', $views['action_email_2fa']);
        $this->assertSame('\App\Views\auth\email_2fa_verify', $views['action_email_2fa_verify']);
        $this->assertSame('\App\Views\auth\email_activate_show', $views['action_email_activate_show']);

        $sidebar = file_get_contents(APPPATH . 'Views/partials/sidebar.php');
        $this->assertIsString($sidebar);
        $this->assertStringContainsString('assets/images/brand/eo-mark-light.png', $sidebar);
        $this->assertStringNotContainsString('bi-parish', $sidebar);
    }

    public function testRemainingAuthAndOnboardingViewsFollowProposalBContract(): void
    {
        $paths = [
            APPPATH . 'Views/auth/set_password.php',
            ROOTPATH . 'MemberPortal/Views/Session/device_verify.php',
            ROOTPATH . 'MemberPortal/Views/Auth/pending_approval.php',
            APPPATH . 'Views/auth/email_2fa_show.php',
            APPPATH . 'Views/auth/email_2fa_verify.php',
            APPPATH . 'Views/auth/email_activate_show.php',
        ];

        foreach ($paths as $path) {
            $view = file_get_contents($path);
            $this->assertIsString($view, $path);
            $this->assertStringContainsString('auth-card-public', $view, $path);
            $this->assertStringContainsString('auth-brand-bar', $view, $path);
            $this->assertStringContainsString('csrf_field()', $view, $path);
            $this->assertStringNotContainsString('badge bg-', $view, $path);
            $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $view, $path);
            $this->assertDoesNotMatchRegularExpression('/\sonclick\s*=/i', $view, $path);
        }
    }
}
