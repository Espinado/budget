<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Budget\UpcomingPaymentReminders;
use App\Services\Push\PushDelivery;
use Illuminate\Console\Command;

class SendPaymentReminders extends Command
{
    protected $signature = 'payments:send-reminders';

    protected $description = 'Отправить утренние напоминания о неоплаченных платежах с датой';

    public function handle(UpcomingPaymentReminders $reminders, PushDelivery $delivery): int
    {
        $sent = 0;

        User::query()
            ->where('payment_reminders_enabled', true)
            ->orderBy('id')
            ->each(function (User $user) use ($reminders, $delivery, &$sent): void {
                $subscriptions = $user->pushSubscriptions()->orderBy('id')->get();

                if ($subscriptions->isEmpty()) {
                    return;
                }

                foreach ($reminders->dueFor($user) as $reminder) {
                    $delivered = false;

                    foreach ($subscriptions as $subscription) {
                        $payload = [
                            'title' => 'Family Money',
                            'body' => $reminder['body'],
                            'url' => '/budget',
                        ];

                        if ($delivery->send($subscription, $payload)) {
                            $delivered = true;
                        }
                    }

                    if ($delivered) {
                        $reminders->markSent($user, $reminder['occurrence_key'], $reminder['payment_on'], $reminder['kind']);
                        $sent++;
                    }
                }
            });

        $this->info(__('Отправлено напоминаний: ').$sent);

        return self::SUCCESS;
    }
}
