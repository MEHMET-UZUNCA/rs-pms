<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Cari hesap ekstresi e-postası (HATA-69): müşteriye yazılmış metin + kendi başına açılan ekstre eki (araç çubuğu / betik / iç adres yok). */
class StatementMail extends Mailable
{
    use Queueable;

    public function __construct(public string $subjectLine, public string $bodyText, public string $signature, public string $fileName, public string $document) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.statement');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->document, $this->fileName)->withMime('text/html')];
    }
}
