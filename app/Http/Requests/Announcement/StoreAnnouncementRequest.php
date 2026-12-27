<?php

declare(strict_types=1);

namespace App\Http\Requests\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAnnouncementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:5000'],
            'target_type' => ['required', 'string', Rule::enum(AnnouncementTargetType::class)],
            'target_certification_id' => [
                'nullable',
                Rule::requiredIf(fn () => $this->input('target_type') === AnnouncementTargetType::Certification->value),
                'string',
                Rule::exists('certifications', 'id'),
            ],
            'target_user_id' => [
                'nullable',
                Rule::requiredIf(fn () => $this->input('target_type') === AnnouncementTargetType::User->value),
                'string',
                Rule::exists('users', 'id')
                    ->where('role', UserRole::Student->value)
                    ->where('status', UserStatus::InProgress->value),
            ],
        ];
    }
}
