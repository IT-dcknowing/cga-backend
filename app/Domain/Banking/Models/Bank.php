<?php

namespace App\Domain\Banking\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Banking\Enums\BankAgreementStatus;
use App\Support\Tenancy\TenantContext;
use Database\Factories\BankFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Banque partenaire (F-BNK-04) : sous convention réseau (organization_id nul, gérée par le CNCGA) ou partenaire
 * local d'un CGA. Un CGA voit les banques du réseau et les siennes ; une banque d'un autre CGA n'existe pas
 * pour lui (liaison de route restreinte, RG-SEC-02).
 *
 * @property string $id
 * @property string|null $organization_id
 * @property string $name
 * @property BankAgreementStatus $agreement_status
 * @property string|null $offers
 * @property bool $active
 */
class Bank extends Model
{
    /** @use HasFactory<BankFactory> */
    use Auditable, HasFactory, HasUlids;

    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'agreement_status' => BankAgreementStatus::class,
            'active' => 'boolean',
        ];
    }

    public function isNetwork(): bool
    {
        return $this->organization_id === null;
    }

    /**
     * Banques du réseau et, pour un CGA, ses partenaires locaux.
     *
     * @param  Builder<Bank>  $query
     * @return Builder<Bank>
     */
    public function scopeVisibleTo(Builder $query, ?string $organizationId): Builder
    {
        return $query->where(static fn (Builder $banks) => $banks->whereNull('organization_id')
            ->when($organizationId !== null, static fn (Builder $own) => $own->orWhere('organization_id', $organizationId)));
    }

    /**
     * Liaison de route : une banque du réseau, ou une banque de l'espace actif ; sinon 404.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        $context = app(TenantContext::class);

        return static::query()
            ->visibleTo($context->has() ? $context->organizationId() : null)
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->first();
    }

    protected static function newFactory(): BankFactory
    {
        return BankFactory::new();
    }
}
