<?php

declare(strict_types=1);

use Talyvane\Core\Config\Config;
use Talyvane\Core\Config\Environment;
use Talyvane\Core\Database\DatabaseConfig;
use Talyvane\Core\Database\PdoConnectionFactory;
use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Response;
use Talyvane\Core\Http\Router;
use Talyvane\Core\Security\SecurityHeaders;
use Talyvane\Booking\BookingConfirmationEligibilityPolicy;
use Talyvane\Booking\BookingActivityConsentPolicy;
use Talyvane\Booking\BookingActivityConsentService;
use Talyvane\Booking\BookingPortalQueryService;
use Talyvane\Booking\BookingPrivacyHoldService;
use Talyvane\Booking\BookingConciergeOperationsService;
use Talyvane\Booking\BookingIntakeService;
use Talyvane\Booking\BookingOfferService;
use Talyvane\Booking\BookingRepository;
use Talyvane\Booking\PrivatePayloadCipher;
use Talyvane\Booking\BookingConfirmationService;
use Talyvane\Booking\BookingCompletionService;
use Talyvane\Booking\AvailabilityReservationService;
use Talyvane\Booking\BookingAvailabilityWindowService;
use Talyvane\Booking\BookingPolicyAcknowledgementService;
use Talyvane\Booking\BookingSafeguardingReviewService;
use Talyvane\Booking\Http\BookingHttpController;
use Talyvane\Admin\Dashboard\AdminDashboardService;
use Talyvane\Admin\Http\AdminHttpController;
use Talyvane\Admin\Http\ProfileAdminHttpController;
use Talyvane\Admin\Http\VerificationAdminHttpController;
use Talyvane\Companion\Http\CompanionProfileHttpController;
use Talyvane\Companion\Discovery\PublicDiscoveryHttpController;
use Talyvane\Companion\Discovery\PublicDiscoveryQueryService;
use Talyvane\Companion\Discovery\PublicDiscoveryRenderer;
use Talyvane\Companion\Discovery\PublicDiscoveryRateLimiter;
use Talyvane\Companion\Profile\PublicProfileQueryService;
use Talyvane\Companion\Media\MediaIntakeService;
use Talyvane\Companion\Media\MediaDeliveryService;
use Talyvane\Companion\Media\MediaPreviewService;
use Talyvane\Companion\Media\MediaRightsService;
use Talyvane\Companion\Media\MediaReviewService;
use Talyvane\Companion\Media\MediaRenditionService;
use Talyvane\Companion\Profile\CompanionProfileService;
use Talyvane\Companion\Profile\ProfileBadgeService;
use Talyvane\Companion\Profile\ProfileAgencyAffiliationService;
use Talyvane\Companion\Profile\ProfileCategoryService;
use Talyvane\Companion\Profile\ProfileComplianceService;
use Talyvane\Companion\Profile\ProfileConsentService;
use Talyvane\Companion\Profile\ProfileMediaService;
use Talyvane\Companion\Profile\ProfileModerationService;
use Talyvane\Companion\Profile\ProfilePublicationService;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\AccountService;
use Talyvane\Identity\AuthenticationService;
use Talyvane\Identity\IdentityLinkNotifier;
use Talyvane\Identity\LoginThrottle;
use Talyvane\Identity\MfaAttemptThrottle;
use Talyvane\Identity\Mfa\MfaService;
use Talyvane\Identity\NativePhpMailTransport;
use Talyvane\Identity\SecurityEventRecorder;
use Talyvane\Identity\Http\IdentityHttpController;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Identity\Verification\VerificationQueueService;
use Talyvane\Identity\Verification\VerificationService;
use Talyvane\Identity\WebAuthn\WebAuthnConfiguration;
use Talyvane\Identity\WebAuthn\WebAuthnService;
use Talyvane\Presentation\ViewRenderer;
use Talyvane\Payments\PaymentCoordinationService;
use Talyvane\Payments\PublicPaymentMethodLogoQuery;
use Talyvane\Payments\PaymentPayloadCipher;
use Talyvane\Payments\Http\PaymentCoordinationHttpController;
use Talyvane\Jurisdiction\JurisdictionPolicyLifecycleService;
use Talyvane\Jurisdiction\ReferenceDataImportService;
use Talyvane\Jurisdiction\Http\JurisdictionAdminHttpController;

$composerAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require_once $composerAutoload;
}
require dirname(__DIR__) . '/app/Core/Autoload.php';

Environment::load(dirname(__DIR__) . '/.env');
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
SecurityHeaders::apply();

try {
    $request = Request::fromGlobals();
    $publicPaymentMethodLogos = [];
    $sharedPdo = null;
    $paymentDisplayEnabled = Config::bool('PAYMENT_COORDINATION_ENABLED', false)
        && Config::bool('IDENTITY_PUBLIC_ENDPOINTS_ENABLED', false)
        && Config::bool('BOOKING_WORKFLOWS_ENABLED', false)
        && Config::bool('CONCIERGE_OPERATIONS_ENABLED', false);
    $paymentJurisdiction = strtoupper(trim(Config::string('PAYMENT_PUBLIC_JURISDICTION', '')));
    $paymentLegalEntity = trim(Config::string('PAYMENT_PUBLIC_LEGAL_ENTITY', ''));
    $paymentActivityScope = trim(Config::string('PAYMENT_PUBLIC_ACTIVITY_SCOPE', ''));
    if ($paymentDisplayEnabled && $paymentJurisdiction !== '' && $paymentLegalEntity !== '' && $paymentActivityScope !== '') {
        $sharedPdo = PdoConnectionFactory::connect(DatabaseConfig::fromEnvironment());
        $publicPaymentMethodQuery = new PublicPaymentMethodLogoQuery($sharedPdo, dirname(__DIR__) . '/public');
        $publicPaymentMethodLogos = $publicPaymentMethodQuery->approved(
            $paymentJurisdiction, $paymentLegalEntity, $paymentActivityScope
        );
    }
    $views = new ViewRenderer();
    $router = new Router();
    $router->get('/', static function (Request $request) use ($views, $publicPaymentMethodLogos): Response {
        return Response::html($views->render('home', $publicPaymentMethodLogos));
    });
    $router->get('/services', static function (Request $request) use ($views, $publicPaymentMethodLogos): Response {
        return Response::html($views->render('services', $publicPaymentMethodLogos));
    });

    if (Config::bool('IDENTITY_PUBLIC_ENDPOINTS_ENABLED', false)) {
        $applicationKey = Config::string('APP_KEY');
        $applicationUrl = Config::string('APP_URL');
        $environment = Config::string('APP_ENV', 'production');
        $urlParts = parse_url($applicationUrl);
        if (
            $environment === 'production'
            && (!is_array($urlParts) || strtolower((string) ($urlParts['scheme'] ?? '')) !== 'https')
        ) {
            throw new RuntimeException('Public identity endpoints require an HTTPS application URL in production.');
        }
        $pdo = $sharedPdo ?? PdoConnectionFactory::connect(DatabaseConfig::fromEnvironment());
        $sessions = new SessionService($pdo);
        $notifier = new IdentityLinkNotifier(
            new NativePhpMailTransport(
                Config::string('MAIL_FROM_ADDRESS'),
                Config::string('MAIL_FROM_NAME', 'Maison Privé')
            ),
            $applicationUrl
        );
        $accounts = new AccountService(
            $pdo,
            new Talyvane\Identity\Security\PasswordHasher(),
            $notifier,
            $sessions
        );
        $mfa = new MfaService($pdo, $applicationKey, $sessions);
        $webauthn = null;
        if (Config::bool('WEBAUTHN_ENABLED', false)) {
            if (!class_exists('Webauthn\\Denormalizer\\WebauthnSerializerFactory')) {
                throw new RuntimeException('Composer dependencies are required when WebAuthn is enabled.');
            }
            $webauthnConfiguration = WebAuthnConfiguration::fromValues(
                true,
                Config::string('WEBAUTHN_RP_ID'),
                $applicationUrl
            );
            $webauthn = new WebAuthnService(
                $pdo,
                $webauthnConfiguration,
                $sessions,
                new MfaAttemptThrottle($pdo),
                new SecurityEventRecorder($pdo, $applicationKey)
            );
        }
        $authentication = new AuthenticationService(
            $pdo,
            $accounts,
            $sessions,
            $mfa,
            new LoginThrottle($pdo, $applicationKey),
            new MfaAttemptThrottle($pdo),
            new SecurityEventRecorder($pdo, $applicationKey)
        );

        (new IdentityHttpController(
            $accounts,
            $authentication,
            $sessions,
            $mfa,
            new LoginThrottle($pdo, hash('sha256', $applicationKey . '|public-actions'), 5, 3600, 900),
            $applicationUrl,
            $webauthn
        ))->register($router);

        $authorization = new AuthorizationService($pdo);

        if (Config::bool('BOOKING_WORKFLOWS_ENABLED', false)
            && Config::bool('CONCIERGE_OPERATIONS_ENABLED', false)) {
            $bookingPolicyVersion = Config::string('BOOKING_POLICY_VERSION', '');
            $approvedJurisdictions = array_values(array_filter(array_map(
                static fn (string $code): string => strtoupper(trim($code)),
                explode(',', Config::string('BOOKING_ALLOWED_JURISDICTIONS', ''))
            )));
            $bookingEligibility = new BookingConfirmationEligibilityPolicy(
                $approvedJurisdictions,
                $bookingPolicyVersion
            );
            $activityCodes = array_values(array_filter(array_map(
                static fn (string $code): string => strtoupper(trim($code)),
                explode(',', Config::string('BOOKING_ALLOWED_ACTIVITY_CODES', ''))
            )));
            $activityPolicyVersion = Config::string('BOOKING_ACTIVITY_POLICY_VERSION', $bookingPolicyVersion);
            $payloadKeyring = [];
            foreach (explode(',', Config::string('BOOKING_PAYLOAD_KEYRING', '')) as $entry) {
                if (trim($entry) === '') {
                    continue;
                }
                $parts = explode(':', trim($entry), 2);
                if (count($parts) !== 2) {
                    throw new RuntimeException('Booking payload keyring configuration is invalid.');
                }
                $decodedKey = base64_decode($parts[1], true);
                if (!is_string($decodedKey) || strlen($decodedKey) !== 32) {
                    throw new RuntimeException('Booking payload keyring configuration is invalid.');
                }
                $payloadKeyring[$parts[0]] = $decodedKey;
            }
            $fingerprintKey = base64_decode(Config::string('BOOKING_PAYLOAD_FINGERPRINT_KEY', ''), true);
            if (!is_string($fingerprintKey) || strlen($fingerprintKey) !== 32) {
                throw new RuntimeException('Booking payload fingerprint key configuration is invalid.');
            }
            $payloadCipher = new PrivatePayloadCipher(
                $payloadKeyring,
                Config::string('BOOKING_PAYLOAD_ACTIVE_KEY_VERSION', ''),
                $fingerprintKey
            );
            $bookingRepository = new BookingRepository($pdo, $authorization);
            (new BookingHttpController(
                $sessions,
                new BookingIntakeService($pdo, $sessions, $bookingRepository, $payloadCipher),
                $bookingRepository,
                new AvailabilityReservationService($pdo, $authorization),
                new BookingAvailabilityWindowService($pdo, $sessions, $approvedJurisdictions),
                new BookingPolicyAcknowledgementService($pdo, $sessions, $bookingPolicyVersion),
                new BookingConfirmationService($pdo, $authorization, $bookingEligibility),
                new BookingCompletionService($pdo, $authorization),
                new BookingSafeguardingReviewService($pdo, $sessions, $authorization),
                new BookingOfferService($pdo, $authorization, approvedJurisdictions: $approvedJurisdictions),
                new BookingConciergeOperationsService($pdo, $authorization, approvedJurisdictions: $approvedJurisdictions),
                new BookingActivityConsentService($pdo, new BookingActivityConsentPolicy($activityCodes), $approvedJurisdictions),
                new BookingPrivacyHoldService($pdo, $sessions, $authorization),
                new BookingPortalQueryService($pdo, $authorization, $payloadCipher),
                $activityPolicyVersion,
                $applicationUrl
            ))->register($router);
            if (Config::bool('PAYMENT_COORDINATION_ENABLED', false)) {
                $paymentPayloadCipher = new PaymentPayloadCipher($payloadKeyring, Config::string('BOOKING_PAYLOAD_ACTIVE_KEY_VERSION', ''));
                $payments = new PaymentCoordinationService($pdo, $sessions, $authorization, $paymentPayloadCipher);
                (new PaymentCoordinationHttpController($payments, $sessions, $applicationUrl))->register($router);
            }
        }
        $configuredMediaPath = trim(Config::string('PRIVATE_MEDIA_STORAGE_PATH', 'var/private-media'));
        $privateMediaRoot = str_starts_with($configuredMediaPath, DIRECTORY_SEPARATOR)
            ? $configuredMediaPath
            : dirname(__DIR__) . DIRECTORY_SEPARATOR . $configuredMediaPath;

        if (Config::bool('COMPANION_PORTAL_ENABLED', false)) {
            $profileService = new CompanionProfileService($pdo, $sessions, $authorization);
            $consentService = new ProfileConsentService($pdo, $sessions, $authorization);
            $categoryService = new ProfileCategoryService($pdo, $sessions, $authorization);
            $mediaIntake = new MediaIntakeService($pdo, $sessions, $authorization, $privateMediaRoot, __DIR__);
            $mediaRights = new MediaRightsService($pdo, $sessions, $authorization);
            $profileMedia = new ProfileMediaService($pdo, $sessions, $authorization);
            (new CompanionProfileHttpController(
                $profileService,
                $consentService,
                $categoryService,
                $mediaIntake,
                $mediaRights,
                $profileMedia,
                new ProfileAgencyAffiliationService($pdo, $sessions, $authorization),
                $sessions,
                $applicationUrl
            ))->register($router);
        }

        if (Config::bool('ADMIN_CONSOLE_ENABLED', false)) {
            $jurisdictionAdmin = new JurisdictionAdminHttpController(
                new JurisdictionPolicyLifecycleService($pdo, $sessions, $authorization),
                new ReferenceDataImportService($pdo, $sessions, $authorization),
                $sessions,
                $applicationUrl
            );
            $jurisdictionAdmin->register($router);

            $dashboard = new AdminDashboardService($pdo, $sessions, $authorization);
            (new AdminHttpController($dashboard, $applicationUrl, paymentCoordinationEnabled: $paymentDisplayEnabled))->register($router);

            $moderation = new ProfileModerationService($pdo, $sessions, $authorization);
            $publication = new ProfilePublicationService($pdo, $sessions, $authorization);
            $compliance = new ProfileComplianceService($pdo, $sessions, $authorization);
            $badges = new ProfileBadgeService($pdo, $sessions, $authorization);
            $categories = new ProfileCategoryService($pdo, $sessions, $authorization);
            $mediaReview = new MediaReviewService($pdo, $sessions, $authorization);
            $renditions = new MediaRenditionService($pdo, $sessions, $authorization, $privateMediaRoot);
            $verificationService = new VerificationService($pdo, $authorization, $sessions);
            $verificationQueue = new VerificationQueueService($pdo, $sessions, $authorization);
            (new VerificationAdminHttpController($sessions, $verificationQueue, $verificationService, $applicationUrl))->register($router);

            (new ProfileAdminHttpController(
                $sessions,
                $moderation,
                $publication,
                $compliance,
                $badges,
                $categories,
                $mediaReview,
                $renditions,
                $applicationUrl,
                new MediaPreviewService($pdo, $sessions, $authorization, $privateMediaRoot)
            ))->register($router);
        }
    }

    $discoveryEnabled = Config::bool('PUBLIC_DISCOVERY_ENABLED', false);
    $indexingEnabled = $discoveryEnabled && Config::bool('PUBLIC_DISCOVERY_INDEXING_ENABLED', false);
    $applicationUrl = Config::string('APP_URL');
    $urlParts = parse_url($applicationUrl);
    if (!is_array($urlParts) || !isset($urlParts['scheme'], $urlParts['host'])
        || !in_array(strtolower((string) $urlParts['scheme']), ['http', 'https'], true)
        || isset($urlParts['user']) || isset($urlParts['pass'])
        || isset($urlParts['query']) || isset($urlParts['fragment'])
        || (isset($urlParts['path']) && !in_array($urlParts['path'], ['', '/'], true))) {
        throw new RuntimeException('APP_URL must be a trusted origin without credentials, path, query or fragment.');
    }
    if (Config::string('APP_ENV', 'production') === 'production'
        && strtolower((string) $urlParts['scheme']) !== 'https') {
        throw new RuntimeException('Public discovery requires an HTTPS application URL in production.');
    }

    $discoveryQuery = null;
    $profileQuery = null;
    $mediaDelivery = null;
    $discoveryRateLimiter = null;
    if ($discoveryEnabled) {
        $discoveryPdo = PdoConnectionFactory::connect(DatabaseConfig::fromEnvironment());
        $discoveryQuery = new PublicDiscoveryQueryService($discoveryPdo);
        $profileQuery = new PublicProfileQueryService($discoveryPdo);
        $configuredMediaPath = trim(Config::string('PRIVATE_MEDIA_STORAGE_PATH', 'var/private-media'));
        $privateMediaRoot = str_starts_with($configuredMediaPath, DIRECTORY_SEPARATOR)
            ? $configuredMediaPath
            : dirname(__DIR__) . DIRECTORY_SEPARATOR . $configuredMediaPath;
        $mediaDelivery = new MediaDeliveryService($discoveryPdo, $privateMediaRoot);
        $discoveryRateLimiter = new PublicDiscoveryRateLimiter($discoveryPdo, Config::string('APP_KEY'));
    }
    (new PublicDiscoveryHttpController(
        $discoveryQuery,
        $profileQuery,
        $mediaDelivery,
        $discoveryEnabled,
        $indexingEnabled,
        rtrim($applicationUrl, '/'),
        new PublicDiscoveryRenderer(),
        $discoveryRateLimiter
    ))->register($router);

    $response = $router->dispatch($request);
    if ($response->status() === 404) {
        $notFound = Response::html($views->render('not-found', $publicPaymentMethodLogos), 404);
        $response = $request->method() === 'HEAD'
            ? new Response('', 404, $notFound->headers())
            : $notFound;
    }
    $response->send();
} catch (Throwable $exception) {
    error_log('Unhandled request exception: ' . $exception::class);
    Response::text('The service is temporarily unavailable.', 500)->send();
}
