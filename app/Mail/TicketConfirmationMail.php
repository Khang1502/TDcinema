<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

class TicketConfirmationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Order $order,
        public readonly Collection $tickets
    ) {}

    public function build(): self
    {
        return $this->subject('TD Cinema - Xác nhận đặt vé '.$this->order->publicReceiptCode())
            ->view('emails.ticket-confirmation');
    }
}
