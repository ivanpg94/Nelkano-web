<?php

declare(strict_types=1);

namespace Drupal\nelkano_home\Authentication;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Symfony\Component\HttpFoundation\Request;

/** Leaves report credentials to their controllers, ahead of OAuth. */
final class ReportEndpointAuthentication implements AuthenticationProviderInterface {

  public function applies(Request $request): bool {
    $path = $request->getPathInfo();
    return match ($request->getMethod()) {
      'POST' => $path === '/api/nelkano/error-reports'
        || preg_match('#\A/api/nelkano/v1/error-reports/[0-9]+/receipt\z#', $path) === 1,
      'PATCH' => preg_match('#\A/api/nelkano/v1/error-reports/[0-9]+/status\z#', $path) === 1,
      default => FALSE,
    };
  }

  public function authenticate(Request $request) {
    // The upload controller checks the player session and Tester permission.
    // The PC controller checks the dedicated PC credential on every request.
    // Neither opaque credential creates a Drupal login identity.
    return NULL;
  }

}
