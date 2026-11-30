<?php

declare(strict_types=1);

namespace Drupal\nelkano_home\EventSubscriber;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\nelkano_home\Controller\ProfileController;
use Drupal\nelkano_home\Service\AccountErasure;
use Drupal\nelkano_home\Service\AppSessions;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/** Per-account mutation locks; never serializes all users or read-only frames. */
final class AccountMutationLockSubscriber implements EventSubscriberInterface {
  public function __construct(private readonly LockBackendInterface $lock, private readonly AccountProxyInterface $currentUser) {}
  public static function getSubscribedEvents(): array {
    return [KernelEvents::CONTROLLER => ['lockMutations', 50], KernelEvents::FINISH_REQUEST => ['release', -250]];
  }

  public function lockMutations(ControllerEvent $event): void {
    if (!$event->isMainRequest()) { return; }
    $request = $event->getRequest();
    if (in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], TRUE)) { return; }
    $route = (string) $request->attributes->get('_route', '');
    if (!str_starts_with($route, 'nelkano_home.') && !$this->currentUser->isAuthenticated()) { return; }
    $db = \Drupal::database();
    $body = json_decode($request->getContent(), TRUE);
    $body = is_array($body) ? $body : $request->request->all();
    $accepts_spectator_invitation = $route === 'nelkano_home.api_spectator_invitations'
      && ($body['operation'] ?? NULL) === 'accept';
    $controller = $event->getController();
    $profile_save = $this->currentUser->isAuthenticated()
      && is_array($controller) && ($controller[0] ?? NULL) instanceof ProfileController
      && ($body['form_id'] ?? NULL) === 'nelkano_account_settings_form';
    $report_upload = $route === 'nelkano_home.api_error_report_create';
    $presence_update = $route === 'nelkano_home.api_friends_presence';
    $game_mutation = str_starts_with($route, 'nelkano_home.api_game_');
    $uids = []; $actor = (int) $this->currentUser->id();
    $header = trim((string) $request->headers->get('Authorization', ''));
    if (preg_match('/^Bearer\s+(nkat_[a-f0-9]{64})$/D', $header, $match) && $db->schema()->tableExists('nelkano_app_session')) {
      $actor = (int) (AppSessions::accountFromAccessToken($match[1])?->id() ?? 0);
    }
    elseif (preg_match('/^Bearer\s+(\d+)\.([a-f0-9]{64})$/D', $header, $match)) {
      // This identifies only valid legacy credentials for locking; the controller
      // still performs its normal authentication and permission checks.
      $candidate = (int) $match[1]; $data = \Drupal::service('user.data');
      $hash = hash('sha256', $match[2]); $now = \Drupal::time()->getRequestTime();
      $tokens = $data->get('nelkano_home', $candidate, 'app_tokens');
      $valid = is_array($tokens) && isset($tokens[$hash]) && (int) $tokens[$hash] >= $now;
      $expected = (string) $data->get('nelkano_home', $candidate, 'app_token_hash');
      $valid = $valid || ($expected !== '' && hash_equals($expected, $hash) && (int) $data->get('nelkano_home', $candidate, 'app_token_expires') >= $now);
      $actor = $valid ? $candidate : 0;
    }
    elseif ($route === 'nelkano_home.api_v2_auth_refresh' && is_string($body['refresh_token'] ?? NULL) && $db->schema()->tableExists('nelkano_app_session')) {
      $actor = (int) $db->select('nelkano_app_session', 's')->fields('s', ['uid'])->condition('refresh_hash', hash('sha256', $body['refresh_token']))->execute()->fetchField();
    }
    if ($actor > 0) { $uids[$actor] = $actor; }
    $foreign_participants = $actor > 0;
    // Credential-only erasure and login do not need to establish a session first.
    if (!$actor && (str_contains($route, 'account_erasure') || str_contains($route, 'login'))) {
      $login = trim((string) ($body['email'] ?? $body['mail'] ?? $body['name'] ?? ''));
      if ($login !== '') {
        $query = $db->select('users_field_data', 'u')->fields('u', ['uid']);
        $row = $query->condition($query->orConditionGroup()->condition('mail', $login)->condition('name', $login))->range(0, 1)->execute()->fetchField();
        if ($row) { $uids[(int) $row] = (int) $row; }
      }
    }
    foreach ($foreign_participants ? ['friendUid', 'friend_uid'] : [] as $key) {
      if (isset($body[$key]) && is_scalar($body[$key]) && (int) $body[$key] > 0) { $uids[(int) $body[$key]] = (int) $body[$key]; }
    }
    if ($foreign_participants && $route === 'nelkano_home.api_friends_request') {
      $friend = (int) (($body['uid'] ?? 0) ?: ($body['id'] ?? 0));
      if ($friend > 0) { $uids[$friend] = $friend; }
    }
    $friend_decisions = ['nelkano_home.api_friends_accept', 'nelkano_home.api_friends_reject', 'nelkano_home.api_friends_remove'];
    if ($foreign_participants && in_array($route, $friend_decisions, TRUE)) {
      // Decision payloads identify a friendship, even when older clients also send uid.
      $id = (int) (($body['friendshipId'] ?? 0) ?: ($body['id'] ?? 0));
      if ($id > 0 && $db->schema()->tableExists('nelkano_friendship')) {
        $friendship = $db->select('nelkano_friendship', 'f')
          ->fields('f', ['requester_uid', 'recipient_uid'])->condition('id', $id)->execute()->fetchAssoc();
        if ($friendship) {
          $requester = (int) $friendship['requester_uid'];
          $recipient = (int) $friendship['recipient_uid'];
          if ($actor === $recipient) {
            $uids[$requester] = $requester;
          }
          elseif ($actor === $requester && $route !== 'nelkano_home.api_friends_accept') {
            $uids[$recipient] = $recipient;
          }
        }
      }
    }
    $game_participants = [];
    $session = (string) ($body['sessionId'] ?? $body['session_id'] ?? '');
    if ($foreign_participants && $session !== '' && $db->schema()->tableExists('nelkano_game_session')) {
      $row = $db->select('nelkano_game_session', 's')->fields('s', ['host_uid', 'guest_uid'])->condition('session_id', $session)->execute()->fetchAssoc();
      if ($row) {
        $game_participants = array_values(array_filter(array_map('intval', $row)));
        foreach ($game_participants as $uid) { $uids[$uid] = $uid; }
      }
    }
    if ($foreign_participants && $session !== '' && $db->schema()->tableExists('nelkano_stream_session')) {
      foreach ($db->select('nelkano_stream_session', 's')->fields('s', ['uid'])->condition('session_id', $session)->execute()->fetchCol() as $uid) { $uids[(int) $uid] = (int) $uid; }
    }
    $subject = $request->attributes->get('user');
    if ($subject instanceof \Drupal\user\UserInterface && (int) $subject->id() > 0) { $uids[(int) $subject->id()] = (int) $subject->id(); }
    sort($uids, SORT_NUMERIC);
    $held = [];
    // Leave room inside the app's 12-second response timeout for the controller.
    $interactive = $profile_save || $report_upload || $accepts_spectator_invitation
      || in_array($route, ['nelkano_home.api_game_session_connect', 'nelkano_home.api_game_session_end'], TRUE);
    // Presence expires on its own. Busy heartbeats must not queue ahead of user actions.
    $deadline = microtime(TRUE) + ($presence_update ? 0 : ($interactive ? 8 : 3));
    $lock_timed_out = FALSE;
    try {
      do {
        foreach ($uids as $uid) {
          $key = AccountErasure::lockKey($uid);
          if (!$this->lock->acquire($key, 300)) {
            break;
          }
          $held[] = $key;
        }
        if (count($held) === count($uids)) {
          break;
        }
        // While one player is busy, let other requests reach the players we locked.
        foreach (array_reverse($held) as $key) { $this->lock->release($key); }
        $held = [];
        if (microtime(TRUE) >= $deadline) {
          $lock_timed_out = TRUE;
          throw new HttpException(409, 'La cuenta está siendo actualizada. Vuelve a intentarlo.');
        }
        usleep(50000);
      } while (TRUE);
      // Identity loaded by an earlier event must not survive a completed deletion.
      \Drupal::entityTypeManager()->getStorage('user')->resetCache($uids);
      foreach ($uids as $uid) {
        // Credential-only anonymous forms must retain the same failure response
        // for unknown/blocked/wrong-password cases; their password guard decides.
        if (!$actor) { continue; }
        $active = $db->select('users_field_data', 'u')->fields('u', ['status'])->condition('uid', $uid)->execute()->fetchField();
        if ($active === FALSE || !(int) $active) { throw new HttpException(409, 'La cuenta ya no está disponible.'); }
      }
      if ($actor && $game_participants && str_starts_with($route, 'nelkano_home.api_game_') && !in_array($actor, $game_participants, TRUE)) {
        throw new HttpException(403, 'La sesión no pertenece a tu cuenta.');
      }
      $request->attributes->set('_nelkano_mutation_locks', $held);
    }
    catch (\Throwable $error) {
      foreach (array_reverse($held) as $key) { $this->lock->release($key); }
      if ($profile_save && $lock_timed_out) {
        $english = str_starts_with($request->getPathInfo(), '/en/');
        $event->setController(static function () use ($english): LocalRedirectResponse {
          \Drupal::messenger()->addWarning($english
            ? 'Your account is busy. Enter your changes again and try saving in a few seconds.'
            : 'La cuenta está ocupada. Vuelve a introducir tus cambios e inténtalo en unos segundos.');
          return new LocalRedirectResponse($english ? '/en/user' : '/user', 303);
        });
        return;
      }
      if (($report_upload || $presence_update || $accepts_spectator_invitation || $game_mutation)
        && $error instanceof HttpException && $error->getStatusCode() === 409) {
        // Existing game clients retry temporary service failures while connecting.
        $retryable = $game_mutation && $lock_timed_out;
        $event->setController(static fn (): JsonResponse => new JsonResponse([
          'ok' => FALSE,
          'code' => $retryable ? 'account_busy' : 'account_conflict',
          'message' => $error->getMessage(),
        ], $retryable ? 503 : 409, $retryable
          ? ['Cache-Control' => 'no-store', 'Retry-After' => '1']
          : ['Cache-Control' => 'no-store']));
        return;
      }
      throw $error;
    }
  }

  public function release(FinishRequestEvent $event): void {
    if (!$event->isMainRequest()) { return; }
    foreach (array_reverse($event->getRequest()->attributes->get('_nelkano_mutation_locks', [])) as $key) { $this->lock->release($key); }
  }
}
