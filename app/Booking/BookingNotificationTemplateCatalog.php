<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;

final class BookingNotificationTemplateCatalog
{
    /** @return array{subject:string,body:string} */
    public function render(string $templateKey): array
    {
        return match ($templateKey) {
            'booking.request_received' => [
                'subject' => 'We received your private enquiry',
                'body' => "Your private enquiry has been received. A concierge will review it and contact you through your verified account channel. Do not reply with sensitive personal information.",
            ],
            'booking.status_updated' => [
                'subject' => 'There is an update to your private enquiry',
                'body' => "There is an update to your private enquiry. Sign in through the official website to review it. Do not share passwords, verification codes or payment details by email.",
            ],
            'booking.offer_available' => [
                'subject' => 'A private enquiry requires your response',
                'body' => "A private enquiry requires your response. Sign in through the official website to review the details and respond. An offer is not a confirmed booking.",
            ],
            'booking.offer_expired' => [
                'subject' => 'A private enquiry offer has expired',
                'body' => "A private enquiry offer has expired. Sign in through the official website if you need further assistance.",
            ],
            'booking.safeguarding_review_required' => [
                'subject' => 'A restricted safeguarding review requires attention',
                'body' => "A restricted safeguarding case requires independent review. Sign in through the official safeguarding portal to review the case. Do not reply with personal or case details.",
            ],
            default => throw new DomainException('Booking notification template is not approved.'),
        };
    }
}
