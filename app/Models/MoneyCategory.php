<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Catégorie de dépense ou de revenu, avec un budget mensuel facultatif. */
class MoneyCategory extends Model
{
    public const TYPES = [
        'expense' => 'Dépense',
        'income' => 'Revenu',
    ];

    public const SCOPES = [
        'both' => 'Perso et pro',
        'perso' => 'Perso',
        'pro' => 'Pro',
    ];

    /** Type de frais de l'app de devis → catégorie synchronisée. */
    public const EXPENSE_KEYS = [
        'materiaux' => 'devis_materiaux',
        'location' => 'devis_location',
        'dechets' => 'devis_dechets',
        'carburant' => 'devis_carburant',
        'outillage' => 'devis_outillage',
        'autre' => 'devis_autre',
    ];

    /** Catégories de départ : [nom, type, portée, couleur, clé système]. */
    public const STARTING = [
        ['Chantiers (paiements des devis)', 'income', 'pro', '#1E7F4F', 'devis_payment'],
        ['Autres recettes pro', 'income', 'pro', '#4CAF7A', null],
        ['Salaire / rémunération', 'income', 'perso', '#2E7DBA', null],
        ['Aides (CAF, prime…)', 'income', 'perso', '#5AA9E6', null],
        ['Remboursements', 'income', 'both', '#7FC8A9', null],
        ['Autres revenus', 'income', 'both', '#9CCC65', null],

        ['Matériaux', 'expense', 'pro', '#C0392B', 'devis_materiaux'],
        ['Location matériel', 'expense', 'pro', '#D35400', 'devis_location'],
        ['Déchetterie', 'expense', 'pro', '#A0522D', 'devis_dechets'],
        ['Carburant, péage, parking', 'expense', 'both', '#E67E22', 'devis_carburant'],
        ['Outillage', 'expense', 'pro', '#B9770E', 'devis_outillage'],
        ['URSSAF, impôts, charges', 'expense', 'both', '#7D3C98', null],
        ['Assurances', 'expense', 'both', '#5B2C6F', null],
        ['Autres frais pro', 'expense', 'pro', '#8E6E53', 'devis_autre'],

        ['Logement (loyer, crédit)', 'expense', 'perso', '#2C3E50', null],
        ['Courses', 'expense', 'perso', '#16A085', null],
        ['Restaurants, sorties', 'expense', 'perso', '#F39C12', null],
        ['Voiture', 'expense', 'perso', '#E74C3C', null],
        ['Énergie, eau', 'expense', 'perso', '#F1C40F', null],
        ['Téléphone, internet', 'expense', 'both', '#3498DB', null],
        ['Abonnements', 'expense', 'both', '#9B59B6', null],
        ['Santé', 'expense', 'perso', '#1ABC9C', null],
        ['Loisirs, vacances', 'expense', 'perso', '#E84393', null],
        ['Shopping, vêtements', 'expense', 'perso', '#FD79A8', null],
        ['Enfants, famille', 'expense', 'perso', '#00B894', null],
        ['Cadeaux', 'expense', 'perso', '#FF7675', null],
        ['Frais bancaires', 'expense', 'both', '#636E72', null],
        ['Autres dépenses', 'expense', 'both', '#8A99A6', null],
    ];

    protected $fillable = ['name', 'type', 'scope', 'color', 'monthly_budget', 'position', 'archived_at'];

    protected function casts(): array
    {
        return ['monthly_budget' => 'integer', 'archived_at' => 'datetime'];
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(MoneyTransaction::class, 'category_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('name');
    }

    /** Catégories de départ (installation, remise à zéro). */
    public static function createStarting(): void
    {
        $rows = [];
        foreach (self::STARTING as $i => [$name, $type, $scope, $color, $key]) {
            $rows[] = [
                'name' => $name, 'type' => $type, 'scope' => $scope, 'color' => $color, 'system_key' => $key,
                'position' => $i + 1, 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        self::query()->insert($rows);
    }

    public static function system(string $key): ?self
    {
        return self::query()->where('system_key', $key)->first();
    }

    public function isIncome(): bool
    {
        return $this->type === 'income';
    }
}
