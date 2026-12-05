<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CfbForecastCoverageAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public array $report) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)->subject('CFB forecast coverage needs attention')
            ->line($this->report['issue_count'].' known upcoming CFB matchups need attention.')
            ->line('Checked '.$this->report['checked_at'].'. Freshness limit: '.$this->report['max_age_hours'].' hours.');
        foreach (array_slice($this->report['issues'], 0, 20) as $game) {
            $message->line($game['name'].' — '.implode(', ', $game['risk_flags']).' ('.($game['kickoff'] ?? 'kickoff unverified').').');
        }

        return $message->line('Check actual discovery/forecast worker outcomes and required source evidence; do not regenerate pregame forecasts after kickoff.')
            ->action('Review CFB Health Checks', route('admin.healthchecks', ['sport' => 'cfb']));
    }
}
