<?php

declare(strict_types=1);

namespace SymSvel\Module\Settings\Http;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use SymSvel\Module\Settings\Service\FunctionalMaintenance;
use SymSvel\Module\Settings\Service\NativeSettingsProvider;

/** Functional policy only. The Back's pre-Composer technical gate takes precedence. */
final readonly class FunctionalMaintenanceSubscriber implements EventSubscriberInterface
{
    public const STATE_ATTRIBUTE = '_symsvel_functional_maintenance';

    public function __construct(private FunctionalMaintenance $maintenance, private LoggerInterface $logger)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // After Symfony routing (32) and normal CORS preflight handling,
        // before any application controller is invoked.
        return [KernelEvents::REQUEST => ['onRequest', 0]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!preg_match('~^/(?:api|apibo|apiopen)(?:/|$)~D', rawurldecode($request->getPathInfo()))) {
            return;
        }

        try {
            $active = $this->maintenance->active();
        } catch (\Exception $exception) {
            // Do not leak connection details or claim a confirmed maintenance state.
            $this->logger->error('Unable to read functional maintenance state.', ['exception' => $exception]);
            $event->setResponse(self::unavailable(['error' => ['code' => 'maintenance_state_unavailable']]));
            return;
        }

        $request->attributes->set(self::STATE_ATTRIBUTE, $active);
        if (!$active || $this->isRecoveryRoute($request)) {
            return;
        }

        $response = self::unavailable([
            'maintenance' => true,
            'maintenance_mode' => 'functional',
            'error' => ['code' => 'maintenance'],
        ]);
        $response->headers->set('X-SymSvel-Maintenance', 'true');
        $event->setResponse($response);
    }

    private function isRecoveryRoute(Request $request): bool
    {
        // Match actual routed controller identity AND path/method, not a
        // broad /apibo exception. Auth and Settings retain all original ACL,
        // origin, token and second-factor checks. No application write bypass.
        $route = $request->attributes->get('_route');
        $path = rawurldecode($request->getPathInfo());
        $method = $request->getMethod();

        if ($method === 'GET') {
            return match ($route) {
                'symsvel_core_liveness' => $path === '/api/health',
                'symsvel_auth_bo_me' => $path === '/apibo/auth/me',
                'symsvel_settings_bo_list' => $path === '/apibo/settings',
                default => false,
            };
        }

        if ($method === 'PUT') {
            return $route === 'symsvel_settings_bo_update'
                && $path === '/apibo/settings/'.NativeSettingsProvider::MAINTENANCE_KEY
                && $request->attributes->get('key') === NativeSettingsProvider::MAINTENANCE_KEY;
        }

        if ($method !== 'POST') {
            return false;
        }

        return match ($route) {
            'symsvel_auth_browser_login' => $path === '/apibo/auth/browser/login',
            'symsvel_auth_browser_second_factor' => $path === '/apibo/auth/browser/second-factor',
            'symsvel_auth_browser_refresh' => $path === '/apibo/auth/browser/refresh',
            'symsvel_auth_browser_logout' => $path === '/apibo/auth/browser/logout',
            'symsvel_auth_bo_login' => $path === '/apibo/auth/login',
            'symsvel_auth_bo_refresh' => $path === '/apibo/auth/refresh',
            'symsvel_auth_bo_logout' => $path === '/apibo/auth/logout',
            'symsvel_auth_bo_reset_complete' => $path === '/apibo/auth/password-reset/complete',
            default => false,
        };
    }

    /** @param array<string, mixed> $payload */
    private static function unavailable(array $payload): JsonResponse
    {
        $response = new JsonResponse($payload, 503);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
