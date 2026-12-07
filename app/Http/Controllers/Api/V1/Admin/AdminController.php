<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Commune;
use App\Support\CommuneCourante;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator as Paginateur;
use Illuminate\Support\Collection;

/** Outils communs aux contrôleurs du bureau (site d'administration). */
abstract class AdminController extends Controller
{
    protected function commune(): Commune
    {
        return request()->user()?->commune ?? CommuneCourante::get();
    }

    protected function communeId(): int
    {
        return (int) (request()->user()?->commune_id ?? CommuneCourante::get()->id);
    }

    protected function parPage(Request $request, int $defaut = 20): int
    {
        return max(1, min((int) $request->integer('par_page', $defaut), 200));
    }

    /** Réponse paginée homogène : { data, meta: { page, pages, total, par_page } }. */
    protected function pagine(LengthAwarePaginator $p, callable $transformer, array $metaEnPlus = []): JsonResponse
    {
        return response()->json([
            'data' => collect($p->items())->map($transformer)->values(),
            'meta' => [
                'page' => $p->currentPage(),
                'pages' => $p->lastPage(),
                'total' => $p->total(),
                'par_page' => $p->perPage(),
            ] + $metaEnPlus,
        ]);
    }

    /** Pagination d'une collection déjà chargée (filtres calculés en PHP, ex. statut). */
    protected function paginerCollection(Collection $items, Request $request, int $defaut = 20): LengthAwarePaginator
    {
        $parPage = $this->parPage($request, $defaut);
        $page = max(1, (int) $request->integer('page', 1));

        return new Paginateur($items->forPage($page, $parPage)->values(), $items->count(), $parPage, $page);
    }

    /** Vrai si la date ISO est valide pour un filtre du / au. */
    protected function periode(Request $request): array
    {
        $d = $request->validate(['du' => ['nullable', 'date'], 'au' => ['nullable', 'date', 'after_or_equal:du']]);

        return [$d['du'] ?? null, $d['au'] ?? null];
    }
}
