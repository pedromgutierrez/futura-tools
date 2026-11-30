<?php

namespace App\EventListener;

use App\Pricing\Engine\PricingException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Erros de REGRA viram 422 com mensagem pronta para a tela ({erro}), em vez de 500.
 * São as exceções que o motor e os serviços lançam de propósito (lista indisponível, total abaixo
 * da oferta, oferta ativa não editável…). Qualquer outra segue o fluxo normal do Symfony.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
final class ApiExceptionListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api')) {
            return;
        }
        $e = $event->getThrowable();
        if ($e instanceof PricingException || $e instanceof \DomainException || $e instanceof \InvalidArgumentException) {
            $event->setResponse(new JsonResponse(['erro' => $e->getMessage()], 422));
        }
    }
}
