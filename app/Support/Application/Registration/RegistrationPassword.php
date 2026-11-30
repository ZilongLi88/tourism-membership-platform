<?php

namespace App\Support\Application\Registration;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/** Presentation adapter for the existing controller and CustomerService password rules. */
final class RegistrationPassword
{
    public static function validate(Request $request): void
    {
        $request->validate(['password' => ['required', 'string', 'confirmed', Password::defaults()]]);
        $password = $request->string('password')->toString();
        // Surface the service's existing new-password requirement before invoking it.
        if (trim($password) === '' || Hash::isHashed($password)) {
            throw ValidationException::withMessages(['password' => 'A new password is required.']);
        }
    }

    /** @return array{minimum: int, zh: list<string>, en: list<string>} */
    public static function requirements(): array
    {
        $minimum = 8;
        foreach (Password::defaults() as $rule) {
            if (is_string($rule) && preg_match('/\Amin:([0-9]+)\z/', $rule, $matches)) {
                $minimum = (int) $matches[1];
            }
        }
        $zh = ['至少'.$minimum.'个字符；请输入新密码，不可仅含空白或使用密码哈希。', '再次输入完全相同的密码进行确认。'];
        $en = ['At least '.$minimum.' characters; enter a new password, not only whitespace or a password hash.', 'Enter exactly the same password again to confirm.'];
        if (app()->isProduction()) {
            $zh[] = '必须含大小写字母、数字和符号，并通过已泄露密码检查。';
            $en[] = 'Include uppercase and lowercase letters, numbers and symbols, and pass the compromised-password check.';
        }

        return ['minimum' => $minimum, 'zh' => $zh, 'en' => $en];
    }

    /** @return array<string, list<string>> */
    public static function fields(ValidationException $error, string $locale): array
    {
        $english = $locale === 'en';
        $result = [];
        foreach ($error->errors() as $field => $ignored) {
            if (! in_array($field, ['password', 'password_confirmation'], true)) {
                $result['_form'] = [RegistrationValidation::message('invalid', $locale)];

                continue;
            }
            $rules = $error->validator->failed()[$field] ?? [];
            if (isset($rules['Confirmed'])) {
                $result['password_confirmation'] = [$english ? 'The passwords do not match. Enter both passwords again.' : '两次输入的密码不一致，请重新输入并确认。'];
                unset($rules['Confirmed']);
                if ($rules === []) {
                    continue;
                }
            }
            $result[$field] = [match (true) {
                isset($rules['Required']) => $english ? 'Enter your password.' : '请输入密码。',
                isset($rules['String']) => $english ? 'Enter a password as text.' : '请输入文字形式的密码。',
                default => ($english ? 'Password requirements: ' : '密码要求：').implode(' ', self::requirements()[$english ? 'en' : 'zh']),
            }];
        }

        return $result;
    }
}
