<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Charge le paramétrage de la mairie depuis database/data/mairie.json
 * (copie de assets/config/mairie.json de l'application Flutter) :
 * commune, quartiers, marchés, taxes et fréquences, catégories et
 * taxes par défaut, activités.
 *
 * Idempotent : on peut le relancer après avoir modifié le fichier,
 * les lignes existantes sont mises à jour (clé = code), rien n'est supprimé.
 *
 *   php artisan db:seed --class=MairieSeeder
 */
class MairieSeeder extends Seeder
{
    public const FREQUENCES = ['journaliere', 'hebdomadaire', 'mensuelle', 'trimestrielle', 'annuelle'];

    /** Fichier à charger (par défaut database/data/mairie.json). */
    private ?string $chemin = null;

    /** Charge un autre fichier (import depuis le site d'administration). */
    public function depuis(string $chemin): static
    {
        $this->chemin = $chemin;

        return $this;
    }

    public function run(): void
    {
        $chemin = $this->chemin ?? database_path('data/mairie.json');
        if (! File::exists($chemin)) {
            throw new RuntimeException("Fichier de paramétrage introuvable : $chemin");
        }

        $config = json_decode(File::get($chemin), true, 512, JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($config) {
            $communeId = $this->commune($config['commune']);
            $quartiers = $this->quartiers($communeId, $config['quartiers']);
            $this->marches($communeId, $quartiers, $config['marches']);
            $taxes = $this->taxes($communeId, $config['taxes']);
            $categories = $this->categories($communeId, $taxes, $config['categories']);
            $this->activites($categories, $config['activites']);
        });

        $this->command?->info(sprintf(
            'Paramétrage chargé : %d quartiers, %d marchés, %d taxes, %d catégories, %d activités.',
            count($config['quartiers']), count($config['marches']), count($config['taxes']),
            count($config['categories']), count($config['activites']),
        ));
    }

    private function commune(array $c): int
    {
        $code = strtoupper($c['prefixeCode']);
        $maintenant = now();

        DB::table('communes')->updateOrInsert(['code' => $code], [
            'nom' => $c['nom'],
            'region' => $c['region'],
            'maire' => $c['maire'],
            'receveur' => $c['receveur'],
            'prefixe_recu' => $c['prefixeRecu'],
            'prefixe_code' => $c['prefixeCode'],
            'contour' => json_encode($c['contour']),
            'source_contour' => isset($c['sourceContour']) ? mb_substr($c['sourceContour'], 0, 255) : null,
            'updated_at' => $maintenant,
        ]);
        DB::table('communes')->where('code', $code)->whereNull('created_at')->update(['created_at' => $maintenant]);

        return (int) DB::table('communes')->where('code', $code)->value('id');
    }

    /** @return array<string,int> code du quartier => id */
    private function quartiers(int $communeId, array $liste): array
    {
        $ids = [];
        foreach ($liste as $q) {
            $centre = $q['centre'] ?? null;
            $this->upsert('quartiers', ['commune_id' => $communeId, 'code' => $q['id']], [
                'nom' => $q['nom'],
                'contour' => json_encode($q['contour']),
                'centre_lat' => $centre[0] ?? null,
                'centre_lng' => $centre[1] ?? null,
                'source' => isset($q['source']) ? mb_substr($q['source'], 0, 255) : null,
            ]);
            $ids[$q['id']] = (int) DB::table('quartiers')
                ->where(['commune_id' => $communeId, 'code' => $q['id']])->value('id');
        }

        return $ids;
    }

    private function marches(int $communeId, array $quartiers, array $liste): void
    {
        foreach ($liste as $m) {
            $quartierId = $quartiers[$m['quartierId']]
                ?? throw new RuntimeException("Marché {$m['id']} : quartier {$m['quartierId']} inconnu.");

            $this->upsert('marches', ['commune_id' => $communeId, 'code' => $m['id']], [
                'quartier_id' => $quartierId,
                'nom' => $m['nom'],
                'lat' => $m['position'][0],
                'lng' => $m['position'][1],
            ]);
        }
    }

    /** @return array<string,int> code de la taxe => id */
    private function taxes(int $communeId, array $liste): array
    {
        $ids = [];
        foreach ($liste as $t) {
            $this->upsert('taxes', ['commune_id' => $communeId, 'code' => $t['code']], [
                'libelle' => $t['libelle'],
                'description' => $t['description'] ?? null,
                'base_legale' => isset($t['baseLegale']) ? mb_substr($t['baseLegale'], 0, 255) : null,
                'tarif_mensuel' => (int) $t['tarifMensuel'],
                'icone' => $t['icone'] ?? null,
                'actif' => true,
            ]);
            $id = (int) DB::table('taxes')->where(['commune_id' => $communeId, 'code' => $t['code']])->value('id');
            $ids[$t['code']] = $id;

            // Fréquences autorisées : on remplace la liste par celle du fichier.
            DB::table('taxe_frequences')->where('taxe_id', $id)->delete();
            foreach ($t['frequences'] as $f) {
                DB::table('taxe_frequences')->insert([
                    'taxe_id' => $id,
                    'frequence' => $this->frequence($f, "taxe {$t['code']}"),
                ]);
            }
        }

        return $ids;
    }

    /** @return array<string,int> code de la catégorie => id */
    private function categories(int $communeId, array $taxes, array $liste): array
    {
        $ids = [];
        foreach ($liste as $k) {
            $this->upsert('categories_etablissement', ['commune_id' => $communeId, 'code' => $k['id']], [
                'libelle' => $k['libelle'],
                'icone' => $k['icone'] ?? null,
                'au_marche' => (bool) ($k['auMarche'] ?? false),
                'actif' => true,
            ]);
            $id = (int) DB::table('categories_etablissement')
                ->where(['commune_id' => $communeId, 'code' => $k['id']])->value('id');
            $ids[$k['id']] = $id;

            // Taxes par défaut de la catégorie : on remplace par celles du fichier.
            DB::table('categorie_taxes')->where('categorie_id', $id)->delete();
            foreach ($k['taxes'] ?? [] as $codeTaxe => $frequence) {
                $taxeId = $taxes[$codeTaxe]
                    ?? throw new RuntimeException("Catégorie {$k['id']} : taxe $codeTaxe inconnue.");
                DB::table('categorie_taxes')->insert([
                    'categorie_id' => $id,
                    'taxe_id' => $taxeId,
                    'frequence_defaut' => $this->frequence($frequence, "catégorie {$k['id']}"),
                ]);
            }
        }

        return $ids;
    }

    private function activites(array $categories, array $liste): void
    {
        foreach ($liste as $a) {
            $categorieId = $categories[$a['categorieId']]
                ?? throw new RuntimeException("Activité {$a['id']} : catégorie {$a['categorieId']} inconnue.");

            $this->upsert('activites', ['code' => $a['id']], [
                'categorie_id' => $categorieId,
                'libelle' => $a['libelle'],
                'actif' => true,
            ]);
        }
    }

    private function frequence(string $f, string $contexte): string
    {
        if (! in_array($f, self::FREQUENCES, true)) {
            throw new RuntimeException("Fréquence inconnue « $f » ($contexte).");
        }

        return $f;
    }

    /** Insère ou met à jour en gérant created_at / updated_at. */
    private function upsert(string $table, array $cle, array $valeurs): void
    {
        $maintenant = now();
        if (DB::table($table)->where($cle)->exists()) {
            DB::table($table)->where($cle)->update($valeurs + ['updated_at' => $maintenant]);
        } else {
            DB::table($table)->insert($cle + $valeurs + ['created_at' => $maintenant, 'updated_at' => $maintenant]);
        }
    }
}
