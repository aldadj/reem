<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Envoi d'e-mails.
 *  - Si BREVO_API_KEY est défini : API Brevo (HTTPS). C'est le choix à faire sur Render gratuit,
 *    qui BLOQUE les ports SMTP (25, 465, 587) : Gmail en SMTP n'y fonctionne pas.
 *  - Sinon : SMTP Laravel classique (MAIL_HOST, MAIL_USERNAME…), par exemple Gmail sur un hébergement qui l'autorise.
 */
class MailSender
{
    public static function send(string $to, string $subject, string $text): bool
    {
        $fromAddress = (string) (config('mail.from.address') ?: env('MAIL_FROM_ADDRESS', ''));
        $fromName = (string) (config('mail.from.name') ?: env('MAIL_FROM_NAME', 'REEM'));

        try {
            $key = trim((string) env('BREVO_API_KEY'), " \t\n\r\0\x0B\"'");
            // Clé API Brevo = « xkeysib-… ». Une clé SMTP (« xsmtpsib-… ») ne marche pas avec l'API : on passe alors par le SMTP (port 2525).
            if ($key && str_starts_with($key, 'xkeysib-')) {
                $res = Http::timeout(15)->withHeaders(['api-key' => $key, 'accept' => 'application/json'])
                    ->post('https://api.brevo.com/v3/smtp/email', [
                        'sender' => ['name' => $fromName, 'email' => $fromAddress],
                        'to' => [['email' => $to]],
                        'subject' => $subject,
                        'textContent' => $text,
                        'htmlContent' => '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.5">' . nl2br(e($text)) . '</div>',
                    ]);
                if ($res->failed()) {
                    Log::error('Brevo : envoi refusé ' . $res->status() . ' ' . $res->body()
                        . ' [clé lue : ' . substr($key, 0, 9) . '… longueur ' . strlen($key) . ' ; expéditeur : ' . ($fromAddress ?: 'VIDE') . ']');

                    return false;
                }

                return true;
            }

            Mail::raw($text, function ($m) use ($to, $subject, $fromAddress, $fromName) {
                $m->to($to)->subject($subject);
                if ($fromAddress) {
                    $m->from($fromAddress, $fromName);
                }
            });

            return true;
        } catch (\Throwable $e) {
            Log::error('Envoi e-mail impossible : ' . $e->getMessage());

            return false;
        }
    }

    public static function codeMail(string $to, string $subject, string $intro, string $code): bool
    {
        $text = "$intro\n\nTon code : $code\n\nIl est valable 10 minutes. Ne le partage avec personne : l'équipe REEM ne te le demandera jamais.\n"
            . "Si tu n'es pas à l'origine de cette demande, ignore simplement ce message.";

        return self::send($to, $subject, $text);
    }
}
