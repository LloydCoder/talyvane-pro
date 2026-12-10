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
    'booking notification templates reject unknown template keys' => static function (): void {
        try {
            (new BookingNotificationTemplateCatalog())->render('booking.private_payload');
        } catch (DomainException) {
            return;
        }
        throw new RuntimeException('Unknown booking notification templates must be rejected.');
    },
];
