<?php

namespace Light\Framework\Screen;

final class SystemSettingsScreens implements ScreenProvider
{
    public function model(): string
    {
        return 'SystemSettings';
    }

    public function screen(string $mode): ?array
    {
        $fields = match ($mode) {
            'general' => [
                'company' => ['label' => 'Company', 'required' => true],
                'company_logo' => ['label' => 'Company logo'],
                'copyright_name' => ['label' => 'Copyright name', 'required' => true],
                'copyright_year' => ['label' => 'Copyright year', 'required' => true],
            ],
            'security' => $this->securityFields(),
            default => null,
        };
        if ($fields === null) {
            return null;
        }

        $form = ['type' => 'form', 'fields' => array_keys($fields)];
        if ($mode === 'security') {
            $groups = [];
            $policy = ['password_contains_uppercase', 'password_contains_lowercase', 'password_contains_numeric', 'password_contains_symbol'];
            foreach (array_keys($fields) as $name) {
                if (!in_array($name, $policy, true)) {
                    $groups[] = ['fields' => [$name]];
                } elseif ($name === $policy[0]) {
                    $groups[] = ['label' => 'Password policy', 'fields' => $policy];
                }
            }
            $form['groups'] = $groups;
        }

        return [
            'schemaVersion' => 1,
            'permission' => 'system.setting',
            'fields' => $fields,
            'screen' => ['layout' => [$form]],
        ];
    }

    private function securityFields(): array
    {
        $checkbox = ['input' => 'checkbox', 'default' => '0'];
        $required = ['required' => true];

        return [
            'webauthn_enabled' => [...$checkbox, 'label' => 'WebAuthn (Passwordless) Authentication Enabled', 'default' => '1'],
            'skip_route_guard_check' => [
                ...$checkbox,
                'label' => 'Skip UI route guard permission check',
                'hint' => 'When enabled, the frontend will not check page permissions before navigation. Backend permissions are still enforced.',
            ],
            'password_contains_uppercase' => [...$checkbox, 'label' => 'Upper Case'],
            'password_contains_lowercase' => [...$checkbox, 'label' => 'Lower Case'],
            'password_contains_numeric' => [...$checkbox, 'label' => 'Number'],
            'password_contains_symbol' => [...$checkbox, 'label' => 'Special Character'],
            'password_min_length' => ['label' => 'Password min Length', 'validation' => 'required|number', 'default' => '8'],
            'two_factor_authentication' => [...$checkbox, 'label' => 'Two factor authentication'],
            'auth_lockout_scope' => [
                ...$required,
                'label' => 'Auth lockout scope',
                'input' => 'select',
                'default' => 'username_ip',
                'options' => [['label' => 'Username + IP', 'value' => 'username_ip'], ['label' => 'IP only', 'value' => 'ip']],
                'hint' => 'IP only shares the login quota across all usernames and counts successful logins too.',
            ],
            'auth_lockout_duration' => [
                ...$required, 'label' => 'Auth lockout duration', 'default' => '15',
                'hint' => 'Rolling time window in minutes. Blocked requests do not extend the window. Default is 15 minutes.',
            ],
            'auth_lockout_attempts' => [
                ...$required, 'label' => 'Auth attempt limit', 'default' => '5',
                'hint' => 'Username + IP counts failed or incomplete attempts; IP only counts all login submissions. Default is 5 attempts.',
            ],
            'access_token_expire' => [
                ...$required, 'label' => 'Access token expiration', 'default' => '900',
                'hint' => 'The access token expiration time in seconds. Default is 900 seconds (15 minutes).',
            ],
            'refresh_token_expire' => [
                ...$required, 'label' => 'Refresh token expiration', 'default' => '604800',
                'hint' => 'The refresh token expiration time in seconds. Default is 604800 seconds (7 days).',
            ],
            'password_expiration' => [...$checkbox, 'label' => 'Password expiration'],
            'password_expiration_duration' => [
                ...$required, 'label' => 'Password expiration duration', 'default' => '90',
                'hint' => 'The number of days before the password expires. Default is 90 days.',
            ],
            'concurrent_login_disabled' => [...$checkbox, 'label' => 'Concurrent login disabled'],
        ];
    }
}
