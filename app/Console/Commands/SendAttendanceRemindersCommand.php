<?php

namespace App\Console\Commands;

use App\Services\AttendanceReminderService;
use Illuminate\Console\Command;

class SendAttendanceRemindersCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'attendance:send-reminders';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Dispatch due WebPush-only Clock-In and Clock-Out attendance reminders across active companies.';

    /**
     * Execute the console command.
     */
    public function handle(AttendanceReminderService $reminderService): int
    {
        $stats = $reminderService->dispatchDueReminders();

        $this->info(
            "Attendance reminders processed: {$stats['clock_in_sent']} clock-in sent, "
            ."{$stats['clock_out_sent']} clock-out sent, {$stats['skipped']} skipped."
        );

        return self::SUCCESS;
    }
}
