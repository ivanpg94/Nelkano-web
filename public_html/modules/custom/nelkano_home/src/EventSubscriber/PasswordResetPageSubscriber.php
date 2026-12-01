<?php

namespace Drupal\nelkano_home\EventSubscriber;

use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\nelkano_home\Controller\AuthController;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class PasswordResetPageSubscriber implements EventSubscriberInterface {

  public function __construct(private readonly ClassResolverInterface $classResolver) {}

  public static function getSubscribedEvents(): array {
    return [
      KernelEvents::VIEW => ['onView', 10],
      KernelEvents::RESPONSE => ['onResponse', -10],
    ];
  }

  public function onView(ViewEvent $event): void {
    $request = $event->getRequest();
    if (!$event->isMainRequest() || $request->attributes->get('_route') !== 'user.reset.form'
      || !$request->isMethod('GET') || $request->isXmlHttpRequest() || $request->getRequestFormat() !== 'html') {
      return;
    }

    // PRLP and Drupal build the form before this subscriber applies the layout.
    $form = $event->getControllerResult();
    if (!is_array($form) || !isset($form['pass']['pass1'], $form['pass']['pass2'])) {
      return;
    }

    $controller = $this->classResolver->getInstanceFromDefinition(AuthController::class);
    $event->setResponse($controller->renderPasswordReset($form, $request->attributes->getInt('uid')));
  }

  public function onResponse(ResponseEvent $event): void {
    if ($event->isMainRequest() && $event->getRequest()->attributes->get('_route') === 'user.reset.form') {
      // Add no-store after Drupal has applied its normal cache headers.
      $event->getResponse()->headers->addCacheControlDirective('no-store');
    }
  }

}
