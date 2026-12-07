<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\ErreurMetier;
use App\Http\Resources\AdministrateurResource;
use App\Models\Administrateur;
use App\Models\Contribuable;
use App\Models\JournalAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Comptes du bureau (super_admin). */
class AdministrateurController extends AdminController
{
    /** GET /admin/administrateurs */
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => AdministrateurResource::collection(
                Administrateur::where('commune_id', $this->communeId())->orderBy('identifiant')->get(),
            )->resolve(),
            'roles' => [
                ['valeur' => 'super_admin', 'libelle' => 'Super administrateur', 'description' => 'Tout, y compris le paramétrage et les comptes'],
                ['valeur' => 'recouvrement', 'libelle' => 'Recouvrement', 'description' => 'Suivi des agents, validations, réclamations'],
                ['valeur' => 'receveur', 'libelle' => 'Receveur', 'description' => 'Caisse, versements, annulations, rapprochement'],
                ['valeur' => 'superviseur', 'libelle' => 'Superviseur', 'description' => 'Lecture et suivi terrain, signalements'],
                ['valeur' => 'lecture', 'libelle' => 'Lecture seule', 'description' => 'Consultation uniquement'],
            ],
        ]);
    }

    /** POST /admin/administrateurs */
    public function store(Request $request): JsonResponse
    {
        $d = $this->valider($request, null);
        $a = Administrateur::create([
            'commune_id' => $this->communeId(),
            'identifiant' => strtoupper($d['identifiant']),
            'nom' => $d['nom'],
            'fonction' => $d['fonction'] ?? 'Bureau de la mairie',
            'email' => $d['email'] ?? null,
            'telephone' => isset($d['telephone']) ? Contribuable::normaliserTelephone($d['telephone']) : null,
            'password' => $d['code'],
            'role' => $d['role'],
            'actif' => $d['actif'] ?? true,
        ]);
        JournalAudit::noter('administrateur.creation', $a, null, $a->only(['identifiant', 'nom', 'role']));

        return response()->json(['data' => (new AdministrateurResource($a))->resolve()], 201);
    }

    /** PATCH /admin/administrateurs/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $a = Administrateur::where('commune_id', $this->communeId())->findOrFail($id);
        $d = $this->valider($request, $a);
        if ($a->id === $request->user()->id && ((isset($d['role']) && $d['role'] !== 'super_admin') || ($d['actif'] ?? true) === false)) {
            throw new ErreurMetier('Vous ne pouvez pas retirer vos propres droits.', 'action_interdite');
        }

        $champs = collect($d)->except(['code', 'identifiant'])->all();
        if (array_key_exists('telephone', $champs)) {
            $champs['telephone'] = $champs['telephone'] ? Contribuable::normaliserTelephone($champs['telephone']) : null;
        }
        if (! empty($d['code'])) {
            $champs['password'] = $d['code'];
        }
        $avant = $a->only(['nom', 'fonction', 'email', 'telephone', 'role', 'actif']);
        $a->update($champs);
        if (($d['actif'] ?? true) === false || ! empty($d['code'])) {
            $a->tokens()->where('id', '!=', $request->user()->currentAccessToken()?->id ?? 0)->delete();
        }
        JournalAudit::noter('administrateur.modification', $a, $avant, collect($champs)->except('password')->all());

        return response()->json(['data' => (new AdministrateurResource($a->fresh()))->resolve()]);
    }

    /** PATCH /admin/profil — l'administrateur connecté change son nom, son téléphone ou son code. */
    public function profil(Request $request): JsonResponse
    {
        $a = $request->user();
        $d = $request->validate([
            'nom' => ['sometimes', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:150', Rule::unique('administrateurs', 'email')->ignore($a->id)],
            'telephone' => ['nullable', 'string', 'max:20'],
            'code_actuel' => ['required_with:code', 'nullable', 'string'],
            'code' => ['nullable', 'string', 'min:4', 'max:100', 'confirmed'],
        ], ['code.confirmed' => 'La confirmation ne correspond pas.', 'code.min' => 'Le code doit comporter au moins 4 caractères.']);

        if (! empty($d['code']) && ! \Illuminate\Support\Facades\Hash::check($d['code_actuel'] ?? '', $a->password)) {
            throw new ErreurMetier('Code actuel incorrect.', 'code_incorrect');
        }
        $champs = collect($d)->only(['nom', 'email', 'telephone'])->all();
        if (array_key_exists('telephone', $champs)) {
            $champs['telephone'] = $champs['telephone'] ? Contribuable::normaliserTelephone($champs['telephone']) : null;
        }
        if (! empty($d['code'])) {
            $champs['password'] = $d['code'];
        }
        $a->update($champs);
        JournalAudit::noter('administrateur.profil', $a, null, collect($champs)->except('password')->keys()->all());

        return response()->json(['data' => (new AdministrateurResource($a->fresh()))->resolve()]);
    }

    private function valider(Request $request, ?Administrateur $a): array
    {
        $req = $a ? 'sometimes' : 'required';

        return $request->validate([
            'identifiant' => [$req, 'string', 'max:30', 'regex:/^[A-Za-z0-9-]+$/', Rule::unique('administrateurs', 'identifiant')->ignore($a?->id)],
            'nom' => [$req, 'string', 'max:150'],
            'fonction' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:150', Rule::unique('administrateurs', 'email')->ignore($a?->id)],
            'telephone' => ['nullable', 'string', 'max:20'],
            'code' => [$a ? 'nullable' : 'required', 'string', 'min:4', 'max:100'],
            'role' => [$req, Rule::in(Administrateur::ROLES)],
            'actif' => ['sometimes', 'boolean'],
        ], [
            'identifiant.unique' => 'Cet identifiant est déjà utilisé.',
            'code.required' => 'Choisissez un code de connexion.',
            'code.min' => 'Le code doit comporter au moins 4 caractères.',
        ]);
    }
}
