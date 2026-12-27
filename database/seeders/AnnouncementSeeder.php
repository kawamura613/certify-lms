<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AnnouncementTargetType;
use App\Enums\CertificationStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\Certification;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AnnouncementSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::query()->where('role', UserRole::Admin)->first();
        $student = User::query()->where('email', 'student@certify-lms.test')->first();
        $cert = Certification::query()->where('status', CertificationStatus::Published)->first();

        if ($admin === null || $student === null || $cert === null) {
            return;
        }

        $activeStudentsCount = User::query()
            ->where('role', UserRole::Student)
            ->where('status', UserStatus::InProgress)
            ->count();

        $samples = [
            [
                'title' => '【重要】年末年始のシステムメンテナンスとサポート窓口について',
                'body' => "日頃より Certify LMS をご利用いただきありがとうございます。\n\n下記の日程にてシステムメンテナンスを実施いたします。\n・日時: 2026年12月30日 02:00〜05:00\n\nメンテナンス時間帯は教材閲覧・模擬試験を含む全機能がご利用いただけません。ご不便をおかけいたしますが、よろしくお願いいたします。",
                'target_type' => AnnouncementTargetType::AllStudents,
                'target_certification_id' => null,
                'target_user_id' => null,
                'dispatched_count' => $activeStudentsCount,
                'dispatched_at' => now()->subDays(3),
            ],
            [
                'title' => "「{$cert->name}」最新シラバス対応の演習問題を追加しました",
                'body' => "「{$cert->name}」を受講中の皆様へ\n\n最新の出題範囲に対応した確認問題および模擬試験問題を追加いたしました。\n「問題演習」および「模擬試験」メニューからぜひ挑戦してみてください！",
                'target_type' => AnnouncementTargetType::Certification,
                'target_certification_id' => $cert->id,
                'target_user_id' => null,
                'dispatched_count' => max(1, $cert->enrollments()->count()),
                'dispatched_at' => now()->subDays(1),
            ],
            [
                'title' => '学習計画のフォローアップに関するご案内',
                'body' => "{$student->name} さん\n\nいつも学習お疲れ様です！現在の学習ペースがとても順調です。\n来月の目標受験日に向けて、疑問点があれば質問掲示板や1on1面談もぜひご活用ください。",
                'target_type' => AnnouncementTargetType::User,
                'target_certification_id' => null,
                'target_user_id' => $student->id,
                'dispatched_count' => 1,
                'dispatched_at' => now()->subHours(5),
            ],
        ];

        foreach ($samples as $sample) {
            $announcement = Announcement::create([
                'title' => $sample['title'],
                'body' => $sample['body'],
                'target_type' => $sample['target_type'],
                'target_certification_id' => $sample['target_certification_id'],
                'target_user_id' => $sample['target_user_id'],
                'dispatched_count' => $sample['dispatched_count'],
                'dispatched_at' => $sample['dispatched_at'],
                'created_by_user_id' => $admin->id,
            ]);

            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => 'App\\Notifications\\AdminAnnouncementNotification',
                'notifiable_type' => $student->getMorphClass(),
                'notifiable_id' => $student->id,
                'data' => json_encode([
                    'notification_type' => 'admin_announcement',
                    'announcement_id' => $announcement->id,
                    'title' => $announcement->title,
                    'message' => mb_strimwidth(preg_replace('/\s+/', ' ', $announcement->body), 0, 100, '…'),
                    'body' => $announcement->body,
                ], JSON_UNESCAPED_UNICODE),
                'read_at' => null,
                'created_at' => $sample['dispatched_at'],
                'updated_at' => $sample['dispatched_at'],
            ]);
        }
    }
}
