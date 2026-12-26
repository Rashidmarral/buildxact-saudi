<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Arabic users must not see Laravel's English built-in messages: validation
 * errors, failed logins, password-reset text and pagination links.
 */
class ArabicSystemMessagesTest extends TestCase
{
    public function test_validation_messages_are_arabic_with_translated_field_names(): void
    {
        app()->setLocale('ar');
        $v = Validator::make(['email' => 'x'], ['name' => 'required', 'email' => 'email', 'issue_date' => 'required']);

        $this->assertTrue($v->fails());
        $errors = $v->errors();
        $this->assertSame('الاسم مطلوب.', $errors->first('name'));
        $this->assertSame('يجب أن يكون البريد الإلكتروني بريداً إلكترونياً صالحاً.', $errors->first('email'));
        $this->assertSame('تاريخ الإصدار مطلوب.', $errors->first('issue_date'));
    }

    public function test_size_rules_use_the_matching_arabic_variant(): void
    {
        app()->setLocale('ar');
        $v = Validator::make(['n' => 1, 's' => 'ab'], ['n' => 'numeric|min:5', 's' => 'string|max:1']);
        $this->assertStringContainsString('لا تقل قيمة', $v->errors()->first('n'));
        $this->assertStringContainsString('عدد أحرف', $v->errors()->first('s'));
    }

    public function test_auth_password_and_pagination_lines_are_arabic(): void
    {
        app()->setLocale('ar');
        $this->assertSame('بيانات الاعتماد هذه لا تطابق سجلاتنا.', __('auth.failed'));
        $this->assertStringContainsString('ثانية', __('auth.throttle', ['seconds' => 5]));
        $this->assertSame('تمت إعادة تعيين كلمة المرور.', __('passwords.reset'));
        $this->assertStringContainsString('التالي', __('pagination.next'));
    }

    public function test_a_field_inside_a_repeated_block_is_named_with_its_row(): void
    {
        app()->setLocale('ar');
        $v = Validator::make(['items' => [['quantity' => 1], ['quantity' => null]]], ['items.*.quantity' => 'required']);
        $this->assertSame('الكمية (السطر 2) مطلوب.', $v->errors()->first('items.1.quantity'));

        app()->setLocale('en');
        $v = Validator::make(['items' => [['quantity' => null]]], ['items.*.quantity' => 'required']);
        $this->assertSame('The quantity (Row 1) field is required.', $v->errors()->first('items.0.quantity'));
    }

    public function test_english_messages_are_unchanged(): void
    {
        app()->setLocale('en');
        $v = Validator::make([], ['name' => 'required']);
        $this->assertSame('The name field is required.', $v->errors()->first('name'));
    }
}
