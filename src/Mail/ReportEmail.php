<?php

declare(strict_types=1);

namespace Padmission\DataLens\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleRecipient;

class ReportEmail extends Mailable
{
    use Queueable;
    use SerializesModels;

    /**
     * Create a new message instance.
     */
    public function __construct(
        public $subject,
        public ?string $body,
        public ?string $filePath,
        public ?string $fileName,
        public CustomReportSchedule $schedule,
        public CustomReportScheduleRecipient $recipient,
        public ?string $downloadLink = null,
        public ?string $downloadLinkExpiryDate = null
    ) {}

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        $fromEmail = config('data-lens.scheduling.from_email')
            ?: config('mail.from.address')
            ?: 'noreply@' . (is_string($appHost) && $appHost !== '' ? $appHost : 'localhost');

        return new Envelope(
            from: $fromEmail,
            subject: $this->subject,
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            markdown: 'data-lens::emails.report',
        );
    }

    /**
     * The plain-text part is rendered from the same view but never parsed as Markdown,
     * so the view must skip the Markdown escapes there or they show up as backslashes.
     *
     * @param  array<string, mixed>  $viewData
     */
    protected function buildMarkdownText($viewData)
    {
        return parent::buildMarkdownText([...$viewData, 'isPlainText' => true]);
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        if ($this->filePath === null || $this->fileName === null) {
            return [];
        }

        return [
            Attachment::fromPath($this->filePath)
                ->as($this->fileName)
                ->withMime($this->getMimeType()),
        ];
    }

    /**
     * Determine the MIME type based on file extension
     */
    private function getMimeType(): string
    {
        if ($this->fileName === null) {
            return 'application/octet-stream';
        }

        $extension = pathinfo($this->fileName, PATHINFO_EXTENSION);

        return match (strtolower($extension)) {
            'csv' => 'text/csv',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls' => 'application/vnd.ms-excel',
            'pdf' => 'application/pdf',
            default => 'application/octet-stream',
        };
    }
}
