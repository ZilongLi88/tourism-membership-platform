<?php

namespace App\Support\Application\Registration;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Static messages only: never interpolate submitted values or validator messages. */
final class RegistrationValidation
{
    public static function locale(Request $request): string
    {
        $selected = $request->header('X-Registration-Locale', $request->query('locale'));

        return in_array($selected, ['en', 'zh'], true) ? $selected : 'zh';
    }

    public static function message(string $category, string $locale): string
    {
        $messages = [
            'required' => ['请填写此项。', 'This field is required.'],
            'string' => ['请输入文字。', 'Enter a text value.'],
            'name' => ['请输入有效姓名，最多512个字符。', 'Enter a valid name, up to 512 characters.'],
            'phone' => ['请输入有效的新西兰手机号码，可使用本地或 +64 格式。', 'Enter a valid New Zealand mobile number in local or +64 format.'],
            'date' => ['请输入有效出生日期（年-月-日）。', 'Enter a valid date of birth (YYYY-MM-DD).'],
            'future' => ['出生日期不能晚于奥克兰今天的日期。', 'Date of birth cannot be later than today in Auckland.'],
            'email' => ['请输入有效电子邮箱，最多255个字符；也可留空。', 'Enter a valid email address, up to 255 characters, or leave it blank.'],
            'address' => ['请输入有效住址，最多1000个字符；也可留空。', 'Enter a valid address, up to 1000 characters, or leave it blank.'],
            'handoff' => ['注册交接凭据最多4096个字符。', 'The registration handoff must not exceed 4096 characters.'],
            'phone_length' => ['手机号码最多64个字符。', 'The mobile number must not exceed 64 characters.'],
            'prohibited' => ['不允许提交此字段。', 'This field must not be submitted.'],
            'invalid' => ['请检查此项填写内容。', 'Please check this field.'],
            'summary' => ['请检查以下填写内容。', 'Please check the fields below.'],
        ];

        return ($messages[$category] ?? $messages['invalid'])[$locale === 'en' ? 1 : 0];
    }

    /** @return array<string, list<string>> */
    public static function fields(ValidationException $error, string $locale): array
    {
        $result = [];
        $failed = $error->validator->failed();
        $domains = ['name' => 'name', 'phone' => 'phone', 'date_of_birth' => 'date', 'email' => 'email', 'home_address' => 'address', 'handoff' => 'handoff'];
        foreach ($error->errors() as $field => $ignored) {
            $rules = $failed[$field] ?? [];
            $category = match (true) {
                isset($rules['Required']) => 'required',
                isset($rules['String']) => 'string',
                isset($rules['Prohibited']) => 'prohibited',
                isset($rules['DateFormat']) => 'date',
                isset($rules['BeforeOrEqual']) => 'future',
                $field === 'phone' && isset($rules['Max']) => 'phone_length',
                default => $domains[$field] ?? 'invalid',
            };
            $safeField = array_key_exists($field, $domains) || in_array($field, ['customer_id', 'auth_account_id'], true) ? $field : '_form';
            $result[$safeField] = [self::message($category, $locale)];
        }

        return $result;
    }
}
