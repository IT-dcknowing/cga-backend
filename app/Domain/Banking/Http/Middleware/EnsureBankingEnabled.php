<?php

namespace App\Domain\Banking\Http\Middleware;

use App\Domain\Organizations\Enums\OrganizationType;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Module de bancabilité invisible tant que le CNCGA ne l'a pas activé pour le CGA (RG-BNK-00) : les routes du
 * module répondent 404 aux agents et aux adhérents d'un CGA où il est désactivé, comme une adresse inexistante.
 */
final class EnsureBankingEnabled
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->context->has()
            && $this->context->organizationType() === OrganizationType::Cga
            && ! $this->context->organization()->banking_enabled) {
            abort(404);
        }

        return $next($request);
    }
}
