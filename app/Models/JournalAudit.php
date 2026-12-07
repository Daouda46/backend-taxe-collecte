<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JournalAudit extends Model
{
    protected $table = 'journal_audit';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['avant' => 'array', 'apres' => 'array'];
    }

    /** Enregistre une action sensible. */
    public static function noter(string $action, ?Model $cible = null, ?array $avant = null, ?array $apres = null): self
    {
        $acteur = auth()->user();

        return static::create([
            'acteur_type' => $acteur ? strtolower(class_basename($acteur)) : 'systeme',
            'acteur_id' => $acteur?->getKey(),
            'action' => $action,
            'cible_type' => $cible ? class_basename($cible) : null,
            'cible_id' => $cible?->getKey(),
            'avant' => $avant,
            'apres' => $apres,
            'ip' => request()?->ip(),
            'user_agent' => mb_substr((string) request()?->userAgent(), 0, 255) ?: null,
        ]);
    }
}
