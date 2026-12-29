<?php

namespace App\Mail;

use App\Models\CustomOrderRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CustomOrderUpdatedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public CustomOrderRequest $customOrder;
    public bool $isSubmissionAck;

    public function __construct(CustomOrderRequest $customOrder, bool $isSubmissionAck = false)
    {
        $this->customOrder = $customOrder;
        $this->isSubmissionAck = $isSubmissionAck;
    }

    public function envelope(): Envelope
    {
        $statusLabel = ucwords(str_replace('_', ' ', (string) ($this->customOrder->status ?: 'updated')));
        $subject = $this->isSubmissionAck
            ? "ProtoKeyLabs Custom Commission Received — {$this->customOrder->reference_number}"
            : "ProtoKeyLabs Custom Commission {$statusLabel} — {$this->customOrder->reference_number}";
        $replyToAddress = (string) config('mail.support_reply_to', 'protokeylabs@gmail.com');
        $replyToName = (string) config('mail.from.name', 'ProtoKeyLabs');

        return new Envelope(
            replyTo: [new Address($replyToAddress, $replyToName)],
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.custom-order-updated',
        );
    }
}
