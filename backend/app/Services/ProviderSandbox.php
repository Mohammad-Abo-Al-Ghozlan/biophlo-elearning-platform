<?php

namespace App\Services;

use App\Contracts\LearningRuntime;
use App\Services\Runtime\RuntimeProgress;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final class ProviderSandbox
{
    public function __construct(
        private readonly MailOutbox $mail,
        private readonly LearningRuntime $runtime,
        private readonly RuntimeProgress $progress,
    ) {}

    /** @return array{delivered: string, bounced: string} */
    public function queueMail(): array
    {
        $this->assertIsolated();
        if (! Config::boolean('mail.delivery.enabled') || Config::string('mail.delivery.key') === ''
            || Config::string('mail.delivery.webhook_secret') === '' || ! $this->hasHttpsOrigin()) {
            throw new LogicException('Configure an isolated Resend sender/key and a reachable HTTPS webhook first.');
        }
        $reference = (string) Str::uuid7();

        return DB::transaction(fn (): array => [
            'delivered' => $this->mail->enqueue('sandbox_check', 'delivered@resend.dev', 'Synthetic delivery check '.$reference, now()->addHour()),
            'bounced' => $this->mail->enqueue('sandbox_check', 'bounced@resend.dev', 'Synthetic bounce check '.$reference, now()->addHour()),
        ]);
    }

    public function mailObserved(string $id, string $scenario): bool
    {
        $this->assertIsolated();
        if (! Str::isUuid($id) || ! in_array($scenario, ['delivered', 'bounced'], true)) {
            throw new LogicException('Use an outbox UUID and an approved sandbox scenario.');
        }
        $recipient = hash_hmac('sha256', 'mail:recipient|'.$scenario.'@resend.dev', Config::string('app.key'));

        return DB::table('biophlo.mail_outbox as m')->join('biophlo.delivery_events as e', 'e.provider_id', '=', 'm.provider_id')
            ->where('m.id', $id)->where('m.kind', 'sandbox_check')->where('m.state', 'sent')->where('m.recipient_key', $recipient)
            ->where('e.type', 'email.'.$scenario)->exists();
    }

    /** @return array{completion: ?string, success: ?string, score: ?float, percent: ?float, seconds: ?int, authenticated_events: int} */
    public function scormObserved(string $attemptId): array
    {
        $this->assertIsolated();
        if (! Str::isUuid($attemptId) || ! Config::boolean('learning.runtime.enabled') || ! $this->hasHttpsOrigin()) {
            throw new LogicException('Provide an attempt UUID from an enabled SCORM sandbox with an HTTPS callback origin.');
        }
        $attempt = $this->progress->attempts()->where('runtime_attempts.id', $attemptId)->whereNotNull('runtime_attempts.registered_at')
            ->join('biophlo.enrollments as e', 'e.id', '=', 'runtime_attempts.enrollment_id')
            ->join('biophlo.users as learner', 'learner.id', '=', 'e.learner_id')
            ->whereRaw("learner.email LIKE '%@biophlo.example.test'")->first(['runtime_attempts.id']);
        if ($attempt === null) {
            throw new LogicException('Only registered attempts for synthetic BIOPHLO fixture learners are eligible.');
        }
        $this->progress->acceptSnapshot($attempt->id, $this->runtime->progress($attempt->id));
        $row = $this->progress->attempts()->where('id', $attempt->id)->firstOrFail(['completion', 'success', 'score', 'percent', 'seconds']);

        return [
            'completion' => $row->completion, 'success' => $row->success,
            'score' => $row->score === null ? null : (float) $row->score,
            'percent' => $row->percent === null ? null : (float) $row->percent,
            'seconds' => $row->seconds === null ? null : (int) $row->seconds,
            'authenticated_events' => DB::table('biophlo.runtime_events')->where('attempt_id', $attempt->id)->count(),
        ];
    }

    private function assertIsolated(): void
    {
        $database = app()->environment('testing') ? 'biophlo_ci' : 'biophlo_dev';
        if (! Config::boolean('learning.provider_sandbox') || ! app()->environment(['local', 'testing'])
            || Config::string('database.connections.pgsql.host') !== '127.0.0.1'
            || Config::string('database.connections.pgsql.database') !== $database
            || DB::scalar('SELECT current_database()') !== $database) {
            throw new LogicException('Use an explicitly enabled local provider sandbox with a disposable loopback database.');
        }
    }

    private function hasHttpsOrigin(): bool
    {
        $url = parse_url(Config::string('app.url'));

        return is_array($url) && ($url['scheme'] ?? null) === 'https' && isset($url['host'])
            && in_array($url['path'] ?? '', ['', '/'], true)
            && ! isset($url['user']) && ! isset($url['pass']) && ! isset($url['query']) && ! isset($url['fragment']);
    }
}
