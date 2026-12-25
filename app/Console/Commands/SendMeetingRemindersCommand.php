<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\MeetingStatus;
use App\Models\Meeting;
use App\Notifications\MeetingReminderNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendMeetingRemindersCommand extends Command
{
    protected $signature = 'notifications:send-meeting-reminders {--window= : 配信タイミング (eve | one_hour_before)}';

    protected $description = '予約済み面談の前日・開始1時間前リマインダー通知を当事者へ送信する';

    public function handle(): int
    {
        $window = (string) $this->option('window');

        if (! in_array($window, ['eve', 'one_hour_before'], true)) {
            $this->error('--window オプションには eve または one_hour_before を指定してください。');

            return self::FAILURE;
        }

        $sentColumn = $window === 'eve' ? 'eve_reminder_sent_at' : 'one_hour_reminder_sent_at';

        [$rangeStart, $rangeEnd] = $window === 'eve'
            ? [now()->addDay()->startOfDay(), now()->addDay()->endOfDay()]
            : [now(), now()->addHour()];

        $dispatchedMeetings = 0;

        Meeting::query()
            ->where('status', MeetingStatus::Reserved->value)
            ->whereNull($sentColumn)
            ->whereBetween('scheduled_at', [$rangeStart, $rangeEnd])
            ->orderBy('id')
            ->chunkById(100, function ($meetings) use ($window, $sentColumn, &$dispatchedMeetings): void {
                foreach ($meetings as $meeting) {
                    $sent = DB::transaction(function () use ($meeting, $window, $sentColumn): bool {
                        $locked = Meeting::query()
                            ->whereKey($meeting->id)
                            ->where('status', MeetingStatus::Reserved->value)
                            ->whereNull($sentColumn)
                            ->lockForUpdate()
                            ->first();

                        if ($locked === null) {
                            return false;
                        }

                        $locked->update([$sentColumn => now()]);
                        $locked->loadMissing(['student', 'coach', 'enrollment.certification']);

                        foreach ([$locked->student, $locked->coach] as $participant) {
                            if ($participant?->canReceiveStandardNotification()) {
                                $participant->notify(new MeetingReminderNotification($locked, $window));
                            }
                        }

                        return true;
                    });

                    if ($sent) {
                        $dispatchedMeetings++;
                    }
                }
            });

        $this->info("面談リマインダー（{$window}）を {$dispatchedMeetings} 件の面談に対して処理しました。");

        return self::SUCCESS;
    }
}
