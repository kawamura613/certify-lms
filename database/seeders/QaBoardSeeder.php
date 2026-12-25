<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\CertificationStatus;
use App\Enums\QaThreadStatus;
use App\Enums\UserRole;
use App\Models\Certification;
use App\Models\QaReply;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Database\Seeder;

class QaBoardSeeder extends Seeder
{
    public function run(): void
    {
        $fixedStudent = User::query()->where('email', 'student@certify-lms.test')->first();
        $otherStudents = User::query()
            ->where('role', UserRole::Student)
            ->when($fixedStudent !== null, fn ($q) => $q->where('id', '!=', $fixedStudent->id))
            ->get();

        $coaches = User::query()->where('role', UserRole::Coach)->get();
        $publishedCertifications = Certification::query()
            ->where('status', CertificationStatus::Published)
            ->orderBy('name')
            ->get();

        if ($publishedCertifications->isEmpty() || ($fixedStudent === null && $otherStudents->isEmpty())) {
            return;
        }

        $threadTemplates = [
            [
                'title' => '【学習方法】基礎タームから応用問題へ進む目安を教えてください',
                'body' => "テキストを1周読み終えたのですが、演習問題の正答率が6割程度です。\nこのまま次のPartへ進んでよいか、それとも今のPartを8割以上にしてから進むべきかアドバイスをいただきたいです。",
                'status' => QaThreadStatus::Resolved,
                'replies_count' => 2,
                'hours_ago' => 120,
                'by_fixed_student' => true,
            ],
            [
                'title' => '模擬試験の時間配分のコツはありますか？',
                'body' => "模擬試験を解いてみると、後半の応用問題で時間が足りなくなってしまいます。\n見直しの時間を確保するために、序盤の問題は1問あたり何分くらいで解くのが理想でしょうか。",
                'status' => QaThreadStatus::Open,
                'replies_count' => 1,
                'hours_ago' => 72,
                'by_fixed_student' => false,
            ],
            [
                'title' => '用語の違いが整理できず混同してしまいます',
                'body' => "似たような専門用語が多く出てきて、選択肢の絞り込みで迷うことが多いです。\n皆さんはどのように比較表やノートにまとめて覚えていますか？",
                'status' => QaThreadStatus::Open,
                'replies_count' => 0,
                'hours_ago' => 24,
                'by_fixed_student' => true,
            ],
            [
                'title' => '公式テキストの演習と模擬試験の難易度の差について',
                'body' => "セクションごとの確認問題では満点が取れるようになりましたが、模擬試験だとひねった表現が多く苦戦しています。\n苦手分野ドリルを重点的に回すのが効果的でしょうか。",
                'status' => QaThreadStatus::Resolved,
                'replies_count' => 3,
                'hours_ago' => 48,
                'by_fixed_student' => false,
            ],
            [
                'title' => '直前期（試験1週間前）の復習スケジュールについて',
                'body' => '来週本番の試験を控えています。新しい問題に手を出すより、これまで間違えた問題の解き直しに集中すべきでしょうか？',
                'status' => QaThreadStatus::Open,
                'replies_count' => 0,
                'hours_ago' => 6,
                'by_fixed_student' => false,
            ],
        ];

        $replyBodies = [
            'ご質問ありがとうございます！まずは全体の全体像を掴むことが大切なので、正答率6〜7割程度で次のPartへ進み、2周目で苦手分野ドリルを使って8割以上を目指すのがおすすめです。',
            '私も同じところでつまずきましたが、用語ごとの「目的」と「具体例」を1行ずつメモに書き出すようにしたら区別できるようになりました！',
            '本番では見直し時間を15分ほど残せるペース配分が理想です。迷った問題にはフラグを立てて後回しにする練習をしてみてください。',
        ];

        $counter = 0;
        foreach ($publishedCertifications as $cert) {
            foreach ($threadTemplates as $index => $template) {
                $author = ($template['by_fixed_student'] && $fixedStudent !== null)
                    ? $fixedStudent
                    : ($otherStudents->isNotEmpty()
                        ? $otherStudents[$counter % $otherStudents->count()]
                        : $fixedStudent);

                $createdAt = now()->subHours($template['hours_ago'] + ($counter * 3));
                $isResolved = $template['status'] === QaThreadStatus::Resolved;

                $thread = QaThread::create([
                    'certification_id' => $cert->id,
                    'user_id' => $author->id,
                    'title' => $template['title'],
                    'body' => $template['body'],
                    'status' => $template['status'],
                    'resolved_at' => $isResolved ? $createdAt->copy()->addHours(10) : null,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);

                for ($r = 0; $r < $template['replies_count']; $r++) {
                    $responder = ($r === 0 && $coaches->isNotEmpty())
                        ? $coaches[$counter % $coaches->count()]
                        : ($otherStudents->isNotEmpty()
                            ? $otherStudents[($counter + $r) % $otherStudents->count()]
                            : $author);

                    $replyCreatedAt = $createdAt->copy()->addHours(($r + 1) * 2);

                    QaReply::create([
                        'qa_thread_id' => $thread->id,
                        'user_id' => $responder->id,
                        'body' => $replyBodies[($counter + $r) % count($replyBodies)],
                        'created_at' => $replyCreatedAt,
                        'updated_at' => $replyCreatedAt,
                    ]);
                }

                $counter++;
            }
        }
    }
}
