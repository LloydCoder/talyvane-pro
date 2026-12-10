<?php

declare(strict_types=1);

use Talyvane\Booking\BookingNotificationTemplateCatalog;

return [
    'booking notification templates are restricted to fixed minimal-content messages' => static function (): void {
        $catalog = new BookingNotificationTemplateCatalog();
        $message = $catalog->render('booking.request_received');
        if ($message['subject'] === '' || $message['body'] === ''
            || str_contains(strtolower($message['body']), 'address')
            || str_contains(strtolower($message['body']), 'itinerary')) {
            throw new RuntimeException('Booking notification must use a fixed minimal-content template.');
        }
    },
    'safeguarding escalation notifications do not expose booking identifiers or case details' => static function (): void {
        $message = (new BookingNotificationTemplateCatalog())->render('booking.safeguarding_review_required');
        if (str_contains(strtolower($message['body']), 'booking id')
            || str_contains(strtolower($message['body']), 'client name')
            || str_contains(strtolower($message['body']), 'meeting address')) {
            throw new RuntimeException('Safeguarding escalation notifications must contain no case-identifying data.');
        }
    },
    'booking notification templates reject unknown template keys' => static function (): void {
        try {
            (new BookingNotificationTemplateCatalog())->render('booking.private_payload');
        } catch (DomainException) {
            return;
        }
        throw new RuntimeException('Unknown booking notification templates must be rejected.');
    },

    'all approved booking notification templates contain only fixed generic content' => static function (): void {
        $catalog = new BookingNotificationTemplateCatalog();
        foreach (['booking.request_received', 'booking.status_updated', 'booking.offer_available', 'booking.offer_expired', 'booking.safeguarding_review_required'] as $key) {
            $message = $catalog->render($key);
            if (!is_string($message['subject']) || !is_string($message['body'])
                || str_contains(strtolower($message['body']), 'http://')
                || str_contains(strtolower($message['body']), 'https://')) {
                throw new RuntimeException('Notification template must not embed user-controlled URLs or payload fields.');
            }
        }
    },
];
