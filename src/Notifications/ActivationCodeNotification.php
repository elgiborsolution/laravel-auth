<?php

namespace ElgiborSolution\Authentication\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/**
 * Activation code for a provisioned user, on the channels chosen at provisioning (`mail`, `database`,
 * `whatsapp` from laravel-whatsapp-meta, `esolution-email` from laravel-email, or any custom channel).
 *
 * Sent synchronously on purpose: a queued notification would store the code in the queue payload. The
 * `database` payload never contains the code (a pending user cannot sign in to read it anyway).
 * Extend this class and set `authentication.activation.notification` to change the texts.
 */
class ActivationCodeNotification extends Notification
{
    /** @param  list<string>  $channels */
    public function __construct(
        #[SensitiveParameter] public readonly string $code,
        public readonly CarbonInterface $expiresAt,
        public readonly array $channels,
        public readonly ?string $tenant = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    public function text(): string
    {
        return "Your activation code is {$this->code}. It expires at {$this->expiresAt->toDateTimeString()}. Do not share it with anyone.";
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Activate your account')->line($this->text());
    }

    /** Payload of the `database` channel: no code. */
    public function toArray(object $notifiable): array
    {
        return ['type' => 'account_activation', 'expires_at' => $this->expiresAt->toIso8601String()];
    }

    /** `whatsapp` channel (laravel-whatsapp-meta): a template when `activation.whatsapp_template` is set, else text. */
    public function toWhatsApp(object $notifiable): object
    {
        $message = 'ESolution\WhatsApp\Notifications\WhatsAppMessage'; // optional package: no hard dependency
        $template = config('authentication.activation.whatsapp_template');

        if (is_array($template) && ! empty($template['name'])) {
            $components = [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $this->code]]]];
            if (! empty($template['copy_code_button'])) { // Meta authentication templates
                $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $this->code]]];
            }

            return $message::template((string) $template['name'], (string) ($template['language'] ?? 'id'), $components)->tenant($this->tenant);
        }

        return $message::text($this->text())->tenant($this->tenant);
    }

    /** `esolution-email` channel (laravel-email). */
    public function toEsolutionEmail(object $notifiable): object
    {
        $message = 'ESolution\LaravelEmail\Notifications\EmailMessage'; // optional package: no hard dependency

        return app($message)->subject('Activate your account')->text($this->text());
    }
}
