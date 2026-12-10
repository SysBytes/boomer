<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserContentProgress;
use App\Models\UserInductionEvidence;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class InductionAuditController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            if (!auth()->user()->hasAnyRole(['admin', 'developer'])) {
                abort(403, 'No autorizado.');
            }
            return $next($request);
        });
    }

    /**
     * Panel gerencial de auditoría de inducción (estrictamente solo lectura).
     */
    public function index(Request $request)
    {
        $isDeveloper = auth()->user()->hasRole('developer');

        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'date_from' => (string) $request->query('date_from', ''),
            'date_to' => (string) $request->query('date_to', ''),
        ];

        $baseQuery = User::query()
            ->where('users.active', 1)
            ->whereHas('inductionEvidences')
            ->whereHas('contentProgress', function ($q) {
                $q->where('status', 'completed')->whereNotNull('completed_at');
            });

        if (!$isDeveloper) {
            $baseQuery->whereDoesntHave('roles', function ($q) {
                $q->where('roles.slug', 'developer');
            });
        }

        // Indicadores gerenciales globales (solo contenidos completados y evidencias vigentes deduplicadas)
        $totalValidEvidences = (clone $baseQuery)
            ->select('users.id')
            ->with([
                'inductionEvidences' => function ($q) {
                    $q->select('id', 'user_id', 'content_id', 'accepted_at')
                        ->orderByDesc('accepted_at')
                        ->orderByDesc('id');
                },
                'contentProgress' => function ($q) {
                    $q->select('id', 'user_id', 'content_id', 'status', 'completed_at')
                        ->where('status', 'completed')
                        ->whereNotNull('completed_at');
                },
            ])
            ->get()
            ->sum(fn (User $employee) => $this->resolveValidEvidences($employee)->count());

        $stats = [
            'total_employees' => (clone $baseQuery)->count(),
            'completed_contents' => UserContentProgress::query()
                ->where('status', 'completed')
                ->whereNotNull('completed_at')
                ->whereHas('user', function ($q) use ($isDeveloper) {
                    $q->where('active', 1)
                        ->whereHas('inductionEvidences');
                    if (!$isDeveloper) {
                        $q->whereDoesntHave('roles', fn ($r) => $r->where('roles.slug', 'developer'));
                    }
                })
                ->count(),
            'total_evidences' => $totalValidEvidences,
        ];

        $query = (clone $baseQuery)
            ->with([
                'roles',
                'inductionEvidences' => function ($q) {
                    $q->with('content')
                        ->orderByDesc('accepted_at')
                        ->orderByDesc('id');
                },
                'contentProgress' => function ($q) {
                    $q->where('status', 'completed')
                        ->whereNotNull('completed_at');
                },
            ])
            ->withCount([
                'contentProgress as completed_contents_count' => function ($q) {
                    $q->where('status', 'completed')->whereNotNull('completed_at');
                },
            ])
            ->withMax('inductionEvidences as last_accepted_at', 'accepted_at');

        if ($filters['search'] !== '') {
            $term = $filters['search'];
            $query->where(function ($q) use ($term) {
                $q->where('users.name', 'like', "%{$term}%")
                    ->orWhere('users.email', 'like', "%{$term}%");
            });
        }

        $dateFrom = $this->parseDate($filters['date_from']);
        $dateTo = $this->parseDate($filters['date_to']);

        if ($dateFrom !== null || $dateTo !== null) {
            $query->whereHas('inductionEvidences', function ($q) use ($dateFrom, $dateTo) {
                if ($dateFrom !== null) {
                    $q->where('accepted_at', '>=', $dateFrom->copy()->startOfDay());
                }
                if ($dateTo !== null) {
                    $q->where('accepted_at', '<=', $dateTo->copy()->endOfDay());
                }
            });
        }

        $employees = $query
            ->orderByDesc('last_accepted_at')
            ->orderBy('users.name')
            ->paginate(15)
            ->withQueryString();

        $employees->getCollection()->each(function (User $employee) {
            $validEvidences = $this->resolveValidEvidences($employee);
            $employee->setRelation('latestValidEvidence', $validEvidences->first());
            $employee->setAttribute('valid_evidences_count', $validEvidences->count());
        });

        return view('backoffice.induction.audit', compact('employees', 'stats', 'filters', 'isDeveloper'));
    }

    /**
     * Detalle de auditoría de un empleado: evidencias recolectadas y desglose de contenidos vistos.
     */
    public function show(Request $request, User $user)
    {
        $isDeveloper = auth()->user()->hasRole('developer');
        $user->loadMissing('roles');

        if (!$isDeveloper && $user->hasRole('developer')) {
            abort(403, 'No autorizado.');
        }

        $user->load([
            'inductionEvidences' => function ($q) {
                $q->with('content')
                    ->orderByDesc('accepted_at')
                    ->orderByDesc('id');
            },
            'contentProgress' => function ($q) {
                $q->where('status', 'completed')
                    ->whereNotNull('completed_at')
                    ->with('content.subcategory.category')
                    ->orderByDesc('completed_at')
                    ->orderByDesc('updated_at');
            },
        ]);

        $visibleRoles = $isDeveloper
            ? $user->roles
            : $user->roles->where('slug', '!=', 'developer');

        $validEvidences = $this->resolveValidEvidences($user);
        $specificCoveredContentIds = $validEvidences
            ->whereNotNull('content_id')
            ->pluck('content_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $evidences = $validEvidences->map(function (UserInductionEvidence $evidence) use ($user, $specificCoveredContentIds) {
            return [
                'id' => $evidence->id,
                'scope_label' => $this->resolveEvidenceScopeLabel($evidence, $user->contentProgress, $specificCoveredContentIds),
                'accepted_at_label' => $evidence->accepted_at
                    ? $evidence->accepted_at->format('d/m/Y H:i:s')
                    : 'Sin fecha',
                'ip_address' => $evidence->ip_address ?: 'No registrada',
                'photo_url' => $evidence->evidence_photo_path
                    ? route('induction.audit.evidence_file', [$evidence->id, 'photo'])
                    : null,
                'signature_url' => $evidence->signature_path
                    ? route('induction.audit.evidence_file', [$evidence->id, 'signature'])
                    : null,
            ];
        })->values();

        $progress = $user->contentProgress->map(function ($item) {
            $seconds = max(0, (int) $item->view_time_seconds);
            $content = $item->content;

            return [
                'title' => $content ? $content->title : 'Contenido eliminado',
                'category' => $content?->subcategory?->category?->name ?? 'N/A',
                'subcategory' => $content?->subcategory?->name ?? 'N/A',
                'type' => $content ? ($content->is_external ? 'Enlace' : strtoupper($content->type)) : 'N/A',
                'is_mandatory' => (bool) ($content?->is_mandatory ?? false),
                'view_time_seconds' => $seconds,
                'view_time_label' => $this->formatSeconds($seconds),
                'status' => 'completed',
                'completed_at_label' => $item->completed_at->format('d/m/Y H:i:s'),
            ];
        })->values();

        return response()->json([
            'employee' => [
                'id' => $user->id,
                'name' => ucwords(mb_strtolower($user->name)),
                'email' => $user->email,
                'status' => 'completed',
                'completed_contents_count' => $progress->count(),
                'roles' => $visibleRoles->pluck('name')->values()->all(),
            ],
            'evidences' => $evidences,
            'progress' => $progress,
        ], 200, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private, max-age=0',
        ]);
    }

    /**
     * Entrega segura de la fotografía selfie o firma digital desde storage privado (solo admin/developer).
     */
    public function evidenceFile(UserInductionEvidence $evidence, string $kind)
    {
        $evidence->loadMissing('user.roles');

        if (!auth()->user()->hasRole('developer') && $evidence->user && $evidence->user->hasRole('developer')) {
            abort(403, 'No autorizado.');
        }

        $path = $kind === 'photo' ? $evidence->evidence_photo_path : $evidence->signature_path;
        $disk = null;

        if ($path) {
            foreach (['local', 'public'] as $candidate) {
                if (Storage::disk($candidate)->exists($path)) {
                    $disk = $candidate;
                    break;
                }
            }
        }

        if (!$disk) {
            abort(404, 'Archivo de evidencia no encontrado.');
        }

        return response()->file(Storage::disk($disk)->path($path), [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
        ]);
    }

    /**
     * Devuelve únicamente la evidencia vigente más reciente por cada documento completado
     * (y como máximo una certificación general si algún contenido completado no tiene evidencia propia).
     */
    private function resolveValidEvidences(User $user): Collection
    {
        $completedContentIds = $user->contentProgress
            ->filter(fn (UserContentProgress $item) => $item->status === 'completed' && $item->completed_at !== null)
            ->pluck('content_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if (empty($completedContentIds)) {
            return collect();
        }

        $orderedEvidences = $user->inductionEvidences
            ->sortByDesc(fn (UserInductionEvidence $ev) => sprintf(
                '%015d-%010d',
                $ev->accepted_at ? $ev->accepted_at->getTimestamp() : 0,
                (int) $ev->id
            ))
            ->values();

        $specificEvidences = $orderedEvidences
            ->filter(fn (UserInductionEvidence $ev) => $ev->content_id !== null && in_array((int) $ev->content_id, $completedContentIds, true))
            ->unique(fn (UserInductionEvidence $ev) => (int) $ev->content_id)
            ->values();

        $coveredContentIds = $specificEvidences
            ->pluck('content_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $valid = $specificEvidences;

        if (!empty(array_diff($completedContentIds, $coveredContentIds))) {
            $generalEvidence = $orderedEvidences->first(fn (UserInductionEvidence $ev) => $ev->content_id === null);
            if ($generalEvidence !== null) {
                $valid = $valid->push($generalEvidence);
            }
        }

        return $valid
            ->sortByDesc(fn (UserInductionEvidence $ev) => sprintf(
                '%015d-%010d',
                $ev->accepted_at ? $ev->accepted_at->getTimestamp() : 0,
                (int) $ev->id
            ))
            ->values();
    }

    /**
     * Resuelve la etiqueta de contenido para cada evidencia, incluyendo certificaciones
     * originadas desde /induction (content_id = null).
     */
    private function resolveEvidenceScopeLabel(
        UserInductionEvidence $evidence,
        Collection $completedProgress,
        array $specificCoveredContentIds
    ): string {
        if ($evidence->content) {
            return 'Confirmación de contenido: ' . $evidence->content->title;
        }

        $uncoveredProgress = $completedProgress
            ->filter(fn (UserContentProgress $item) => $item->content !== null && !in_array((int) $item->content_id, $specificCoveredContentIds, true));

        $titles = $uncoveredProgress
            ->filter(fn (UserContentProgress $item) => (bool) $item->content->is_mandatory)
            ->map(fn (UserContentProgress $item) => $item->content->title)
            ->unique()
            ->values();

        if ($titles->isEmpty()) {
            $titles = $uncoveredProgress
                ->map(fn (UserContentProgress $item) => $item->content->title)
                ->unique()
                ->values();
        }

        if ($titles->isEmpty()) {
            $titles = $completedProgress
                ->filter(fn (UserContentProgress $item) => $item->content !== null)
                ->map(fn (UserContentProgress $item) => $item->content->title)
                ->unique()
                ->values();
        }

        if ($titles->isNotEmpty()) {
            return 'Confirmación de contenido: ' . $titles->implode(', ');
        }

        return 'Confirmación de contenido';
    }

    private function parseDate(string $value): ?Carbon
    {
        if ($value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function formatSeconds(int $seconds): string
    {
        $mins = intdiv($seconds, 60);
        $secs = $seconds % 60;

        if ($mins === 0) {
            return $secs . 's';
        }

        return sprintf('%02d:%02d (%ds)', $mins, $secs, $seconds);
    }
}
