<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Zamanlanmış görev e-postası: kısa metin ve rapor ekleri (Excel için CSV, yazdırılabilir HTML). */
class ScheduledReportMail extends Mailable
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, string>  $files  dosya adı => içerik
     */
    public function __construct(public string $subjectLine, public string $bodyText, public string $title, public array $filters, public int $rows, public array $files) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.scheduled-report');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return array_map(fn ($name) => Attachment::fromData(fn () => $this->files[$name], $name)
            ->withMime(str_ends_with($name, '.csv') ? 'text/csv' : 'text/html'), array_keys($this->files));
    }
}
