<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Comptes de test repris de l'application Flutter (code / PIN : 1234).
 * À NE PAS lancer en production.
 *
 *   php artisan db:seed --class=ComptesTestSeeder
 */
class ComptesTestSeeder extends Seeder
{
    public function run(): void
    {
        $communeId = (int) DB::table('communes')->where('code', 'KRG')->value('id');
        if (! $communeId) {
            $this->command?->error('Lancez d\'abord MairieSeeder.');

            return;
        }

        $pin = Hash::make('1234');
        $maintenant = now();

        DB::table('administrateurs')->updateOrInsert(['identifiant' => 'ADM-001'], [
            'commune_id' => $communeId,
            'nom' => 'Traoré Adama',
            'fonction' => 'Responsable du recouvrement – Mairie de Korhogo',
            'password' => $pin,
            'role' => 'super_admin',
            'actif' => true,
            'created_at' => $maintenant,
            'updated_at' => $maintenant,
        ]);

        $agents = [
            [
                'matricule' => 'AGT-0012',
                'nom' => 'Koné Ibrahim',
                'telephone' => '0505121212',
                'fonction' => 'Agent collecteur – Secteur Nord',
                'quartiers' => ['commerce', 'koko', 'haoussabougou', 'sossoribougou', 'residentiel', 'dyegbe', 'nouveau-quartier', 'koumingekaha'],
            ],
            [
                'matricule' => 'AGT-0027',
                'nom' => 'Silué Nanga Mariam',
                'telephone' => '0101272727',
                'fonction' => 'Agent collecteur – Secteur Sud',
                'quartiers' => ['air-france', 'quartier-14', 'soba', 'premafolo', 'teguere', 'ali-kader', 'nianelekaha', 'kpaterekaha'],
            ],
        ];

        foreach ($agents as $a) {
            DB::table('agents')->updateOrInsert(['matricule' => $a['matricule']], [
                'commune_id' => $communeId,
                'nom' => $a['nom'],
                'telephone' => $a['telephone'],
                'pin_hash' => $pin,
                'fonction' => $a['fonction'],
                'actif' => true,
                'created_at' => $maintenant,
                'updated_at' => $maintenant,
            ]);
            $agentId = DB::table('agents')->where('matricule', $a['matricule'])->value('id');

            $quartierIds = DB::table('quartiers')
                ->where('commune_id', $communeId)
                ->whereIn('code', $a['quartiers'])
                ->pluck('id');
            DB::table('agent_quartier')->where('agent_id', $agentId)->delete();
            foreach ($quartierIds as $qid) {
                DB::table('agent_quartier')->insert(['agent_id' => $agentId, 'quartier_id' => $qid]);
            }
        }

        DB::table('contribuables')->updateOrInsert(['telephone' => '0707070707'], [
            'commune_id' => $communeId,
            'code' => 'CTB-0001',
            'nom' => 'Coulibaly',
            'prenoms' => 'Awa',
            'cni' => 'CI002458791',
            'created_at' => $maintenant,
            'updated_at' => $maintenant,
        ]);

        // Compteurs : on démarre après les numéros utilisés dans les données de test de l'app.
        $sequences = [
            ['type' => 'recu', 'annee' => (int) $maintenant->year, 'valeur' => 4820],
            ['type' => 'plaque', 'annee' => 0, 'valeur' => 3240],
            ['type' => 'reclamation', 'annee' => (int) $maintenant->year, 'valeur' => 88],
            ['type' => 'contribuable', 'annee' => 0, 'valeur' => 1],
        ];
        foreach ($sequences as $s) {
            $cle = ['commune_id' => $communeId, 'type' => $s['type'], 'annee' => $s['annee']];
            if (! DB::table('sequences')->where($cle)->exists()) {
                DB::table('sequences')->insert($cle + ['valeur' => $s['valeur'], 'updated_at' => $maintenant]);
            }
        }
    }
}
