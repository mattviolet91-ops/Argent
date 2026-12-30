<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Un compte de banque trouvé chez Qonto ou myPOS, et le compte de l'app qu'il alimente (null : pas suivi). */
class MoneyBankLink extends Model
{
    /** Au-delà, les plus anciennes opérations supprimées sont oubliées. */
    private const MAX_IGNORED = 500;

    protected $fillable = ['provider', 'external_id', 'name', 'iban_end', 'account_id', 'since', 'balance', 'ignored', 'opening_before', 'last_synced_at'];

    protected function casts(): array
    {
        return ['since' => 'date', 'balance' => 'integer', 'ignored' => 'array', 'opening_before' => 'array', 'last_synced_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class, 'account_id');
    }

    /** Opérations arrivées de ce compte de banque. */
    public function transactions(): HasMany
    {
        return $this->hasMany(MoneyTransaction::class, 'bank_link_id');
    }

    /** Comptes de banque reliés à un compte de l'app (pas archivé). */
    public function scopeFollowed(Builder $query): Builder
    {
        return $query->whereIn('account_id', MoneyAccount::query()->active()->select('id'));
    }

    /** Opération supprimée à la main : elle ne reviendra pas à la prochaine mise à jour. */
    public function ignore(string $ref): void
    {
        $this->update(['ignored' => array_slice(array_values(array_unique([...(array) $this->ignored, $ref])), -self::MAX_IGNORED)]);
    }
}
