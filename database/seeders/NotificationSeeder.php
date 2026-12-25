<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class NotificationSeeder extends Seeder
{
    public function run(): void
    {
        $student = User::query()->where('email', 'student@certify-lms.test')->first();
        $coach = User::query()->where('email', 'coach@certify-lms.test')->first();

        if ($student === null || $coach === null) {
            return;
        }

        $chatRoom = ChatRoom::query()->first();
        $qaThread = QaThread::query()->first();
        $meeting = Meeting::query()->first();
        $enrollment = Enrollment::query()->where('user_id', $student->id)->first();

        $chatUrl = $chatRoom ? route('chat.show', $chatRoom, false) : '/chat-rooms';
        $qaUrl = $qaThread ? route('qa-board.show', $qaThread, false) : '/qa-board';
        $meetingUrl = $meeting ? route('meetings.show', $meeting, false) : '/meetings';
        $enrollmentUrl = $enrollment ? route('enrollments.show', $enrollment, false) : '/dashboard';

        $studentSamples = [
            [
                'type' => 'App\\Notifications\\QaReplyReceivedNotification',
                'data' => [
                    'notification_type' => 'qa_reply_received',
                    'title' => '質問「【学習方法】基礎タームから応用問題へ進む目安を教えてください」に回答が届きました',
                    'message' => 'コーチ太郎さん: ご質問ありがとうございます！まずは全体の全体像を掴むことが大切なので…',
                    'url' => $qaUrl,
                ],
                'read' => false,
            ],
            [
                'type' => 'App\\Notifications\\ChatMessageReceivedNotification',
                'data' => [
                    'notification_type' => 'chat_message_received',
                    'title' => 'コーチ太郎さんからメッセージが届きました',
                    'message' => '「基本情報技術者試験」: 今週の学習進捗はいかがでしょうか？',
                    'url' => $chatUrl,
                ],
                'read' => false,
            ],
            [
                'type' => 'App\\Notifications\\MeetingCanceledNotification',
                'data' => [
                    'notification_type' => 'meeting_canceled',
                    'title' => '面談予約がキャンセルされました',
                    'message' => 'コーチ太郎さんが面談をキャンセルしました。',
                    'url' => $meetingUrl,
                ],
                'read' => true,
            ],
            [
                'type' => 'App\\Notifications\\CompletionApprovedNotification',
                'data' => [
                    'notification_type' => 'completion_approved',
                    'title' => '「基本情報技術者試験」の修了証が発行されました',
                    'message' => 'おめでとうございます！受講登録詳細画面から修了証を確認・ダウンロードできます。',
                    'url' => $enrollmentUrl,
                ],
                'read' => true,
            ],
        ];

        for ($i = 0; $i < 24; $i++) {
            $sample = $studentSamples[$i % count($studentSamples)];
            $createdAt = now()->subHours($i * 2 + 1);
            $isRead = $i >= 6 ? true : $sample['read'];

            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => $sample['type'],
                'notifiable_type' => $student->getMorphClass(),
                'notifiable_id' => $student->id,
                'data' => json_encode($sample['data'], JSON_UNESCAPED_UNICODE),
                'read_at' => $isRead ? $createdAt->copy()->addMinutes(30) : null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        $coachSamples = [
            [
                'type' => 'App\\Notifications\\MeetingReservedNotification',
                'data' => [
                    'notification_type' => 'meeting_reserved',
                    'title' => '受講生花子さんから面談が予約されました',
                    'message' => '「基本情報技術者試験」の面談予約が入りました。',
                    'url' => $meetingUrl,
                ],
                'read' => false,
            ],
            [
                'type' => 'App\\Notifications\\ChatMessageReceivedNotification',
                'data' => [
                    'notification_type' => 'chat_message_received',
                    'title' => '受講生花子さんさんからメッセージが届きました',
                    'message' => '「基本情報技術者試験」: 次回の面談で模擬試験の結果を相談したいです。',
                    'url' => $chatUrl,
                ],
                'read' => false,
            ],
            [
                'type' => 'App\\Notifications\\MeetingCanceledNotification',
                'data' => [
                    'notification_type' => 'meeting_canceled',
                    'title' => '面談予約がキャンセルされました',
                    'message' => '受講生花子さんが面談をキャンセルしました。',
                    'url' => $meetingUrl,
                ],
                'read' => true,
            ],
        ];

        foreach ($coachSamples as $idx => $sample) {
            $createdAt = now()->subHours($idx * 4 + 2);
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => $sample['type'],
                'notifiable_type' => $coach->getMorphClass(),
                'notifiable_id' => $coach->id,
                'data' => json_encode($sample['data'], JSON_UNESCAPED_UNICODE),
                'read_at' => $sample['read'] ? $createdAt->copy()->addMinutes(20) : null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }
    }
}
