<?php

declare(strict_types=1);

namespace App\Services\Lending;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsEventListener(priority: 20)]
final readonly class LendingStockConflictSubscriber
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        if (!LendingConflict::protectsStock($event->getThrowable())) {
            return;
        }

        $message = $this->translator->trans('lending.stock_locked');
        $event->setResponse(str_starts_with($event->getRequest()->getPathInfo(), '/api/')
            ? new JsonResponse(['detail' => $message], Response::HTTP_CONFLICT)
            : new Response($message, Response::HTTP_CONFLICT, ['Content-Type' => 'text/plain; charset=UTF-8']));
    }
}
