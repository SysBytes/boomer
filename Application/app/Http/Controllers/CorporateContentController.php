<?php

namespace App\Http\Controllers;

use App\Models\CorporateContent;
use App\Models\DocumentSubcategory;
use App\Models\Role;
use App\Models\User;
use App\Models\UserContentProgress;
use App\Models\UserInductionEvidence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CorporateContentController extends Controller
{
    /** Disco donde se almacenan los archivos físicos (PDF / video local). */
    private const DISK = 'local';

    /** Carpeta dentro del disco. */
    private const FOLDER = 'induction';

    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            if (!auth()->user()->hasAnyRole(['admin', 'developer'])) {
                abort(403, 'No autorizado.');
            }
            return $next($request);
        });
    }

    public function index()
    {
        $isDeveloper = auth()->user()->hasRole('developer');

        $contents = CorporateContent::with(['subcategory.category', 'roles', 'targetUser'])
            ->orderByDesc('id')
            ->get();

        // Conteo de visualizados vs. habilitados por contenido
        $contents->each(function (CorporateContent $content) use ($isDeveloper) {
            $recipientIds = $content->recipientUsers($isDeveloper)->pluck('users.id');

            $viewedCount = $content->userProgress()
                ->where('status', 'completed')
                ->whereIn('user_id', $recipientIds)
                ->count();

            $content->setAttribute('recipients_count', $recipientIds->count());
            $content->setAttribute('viewed_count', $viewedCount);
        });

        return view('backoffice.induction.content.index', compact('contents'));
    }

    /**
     * Detalle de quiénes han visto y quiénes faltan por ver un contenido.
     */
    public function viewers(CorporateContent $content)
    {
        $isDeveloper = auth()->user()->hasRole('developer');

        $recipients = $content->recipientUsers($isDeveloper)
            ->with('roles')
            ->orderBy('name')
            ->get();

        $progress = $content->userProgress()
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->get()
            ->keyBy('user_id');

        $viewedUsers = $recipients->filter(fn ($user) => $progress->has($user->id));
        $viewedUserIds = $viewedUsers->pluck('id')->all();

        $contentEvidences = empty($viewedUserIds)
            ? collect()
            : UserInductionEvidence::whereIn('user_id', $viewedUserIds)
                ->where('content_id', $content->id)
                ->orderByDesc('accepted_at')
                ->orderByDesc('id')
                ->get()
                ->groupBy('user_id')
                ->map->first();

        $generalEvidences = ($content->is_mandatory && !empty($viewedUserIds))
            ? UserInductionEvidence::whereIn('user_id', $viewedUserIds)
                ->whereNull('content_id')
                ->orderByDesc('accepted_at')
                ->orderByDesc('id')
                ->get()
                ->groupBy('user_id')
                ->map->first()
            : collect();

        $viewed = $viewedUsers
            ->map(fn ($user) => (object) [
                'user' => $user,
                'viewed_at' => $progress[$user->id]->completed_at,
                'evidence' => $contentEvidences->get($user->id) ?? $generalEvidences->get($user->id),
            ])
            ->sortByDesc('viewed_at')
            ->values();

        $pending = $recipients
            ->reject(fn ($user) => $progress->has($user->id))
            ->values();

        $content->load(['subcategory.category', 'roles', 'targetUser']);

        return view('backoffice.induction.content.viewers', compact('content', 'viewed', 'pending', 'recipients'));
    }

    /**
     * Sirve de forma privada la fotografía selfie o firma digital de una confirmación de lectura.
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
     * Elimina el registro completo de visualización y evidencias (selfie y firma) de un usuario
     * para este contenido y, si es obligatorio y activo, reabre su inducción pendiente.
     */
    public function resetUserView(CorporateContent $content, User $user)
    {
        if (!auth()->user()->hasRole('developer') && $user->hasRole('developer')) {
            abort(403, 'No autorizado.');
        }

        $contentId = (int) $content->getKey();
        $userId = (int) $user->getKey();
        if ($contentId <= 0 || $userId <= 0) {
            abort(404);
        }

        $result = DB::transaction(function () use ($content, $user, $contentId, $userId) {
            $deletedProgress = UserContentProgress::where('content_id', $contentId)
                ->where('user_id', $userId)
                ->delete();

            // Evidencias específicas únicamente de este usuario y este contenido
            $evidencesToDelete = UserInductionEvidence::query()
                ->where('user_id', $userId)
                ->where('content_id', $contentId)
                ->get();

            // Si es obligatorio, solo eliminar la certificación general (content_id = null) si ningún otro
            // contenido obligatorio aún completado del mismo usuario depende de ella.
            if ($content->is_mandatory) {
                $specificCoveredContentIds = UserInductionEvidence::query()
                    ->where('user_id', $userId)
                    ->whereNotNull('content_id')
                    ->pluck('content_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $otherMandatoryDependsOnGeneral = UserContentProgress::query()
                    ->where('user_id', $userId)
                    ->where('content_id', '!=', $contentId)
                    ->where('status', 'completed')
                    ->whereNotNull('completed_at')
                    ->when(!empty($specificCoveredContentIds), function ($q) use ($specificCoveredContentIds) {
                        $q->whereNotIn('content_id', $specificCoveredContentIds);
                    })
                    ->whereHas('content', function ($q) {
                        $q->where('is_mandatory', true);
                    })
                    ->exists();

                if (!$otherMandatoryDependsOnGeneral) {
                    $generalEvidences = UserInductionEvidence::query()
                        ->where('user_id', $userId)
                        ->whereNull('content_id')
                        ->get();
                    $evidencesToDelete = $evidencesToDelete->concat($generalEvidences);
                }
            }

            if ($deletedProgress === 0 && $evidencesToDelete->isEmpty()) {
                return [
                    'found' => false,
                    'pathsToCheck' => [],
                    'reopenedInduction' => false,
                ];
            }

            $pathsToCheck = $evidencesToDelete
                ->flatMap(fn (UserInductionEvidence $evidence) => [$evidence->evidence_photo_path, $evidence->signature_path])
                ->filter(fn ($path) => is_string($path) && $path !== '')
                ->unique()
                ->values()
                ->all();

            $evidenceIds = $evidencesToDelete->pluck('id')->all();
            if (!empty($evidenceIds)) {
                UserInductionEvidence::query()
                    ->where('user_id', $userId)
                    ->whereIn('id', $evidenceIds)
                    ->delete();
            }

            $reopenedInduction = false;
            if (
                $content->is_mandatory
                && $content->is_active
                && $user->induction_status === 'completed'
                && !$user->hasAnyRole(['admin', 'developer'])
                && CorporateContent::visibleTo($user)->whereKey($contentId)->exists()
            ) {
                $user->update(['induction_status' => 'pending']);
                $reopenedInduction = true;
            }

            return [
                'found' => true,
                'pathsToCheck' => $pathsToCheck,
                'reopenedInduction' => $reopenedInduction,
            ];
        });

        if (!$result['found']) {
            return redirect()
                ->route('induction.contents.viewers', $contentId)
                ->with('error', 'No existe un registro de visualización para este usuario en este contenido.');
        }

        foreach ($result['pathsToCheck'] as $path) {
            $stillReferenced = UserInductionEvidence::query()
                ->where(function ($q) use ($path) {
                    $q->where('evidence_photo_path', $path)
                        ->orWhere('signature_path', $path);
                })
                ->exists();

            if (!$stillReferenced) {
                $this->deleteStoredFile($path);
            }
        }

        $displayName = ucwords(mb_strtolower($user->name));
        $message = $result['reopenedInduction']
            ? "Se eliminó la visualización y las evidencias (fotografía y firma) de \"{$content->title}\" para {$displayName}; su inducción pasó nuevamente a estado pendiente para obligarlo a ver este contenido."
            : "Se eliminó la visualización y las evidencias (fotografía y firma) de \"{$content->title}\" para {$displayName}. El contenido volvió a estado pendiente para este usuario.";

        return redirect()
            ->route('induction.contents.viewers', $contentId)
            ->with('success', $message);
    }

    public function create()
    {
        return view('backoffice.induction.content.create', $this->formData());
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        $submissionToken = trim((string) $request->input('_submission_token', ''));
        $lockKey = null;

        if ($submissionToken !== '') {
            $lockKey = 'induction_content_submit:' . auth()->id() . ':' . sha1($submissionToken);
            if (!Cache::add($lockKey, true, now()->addMinutes(10))) {
                return redirect()->route('induction.contents.index')->with('success', 'Contenido creado correctamente.');
            }
        }

        try {
            $payload = $this->buildPayload($request, $data);

            $content = CorporateContent::create($payload);

            if ($data['target_type'] === 'roles') {
                $this->syncRoles($content, $data['roles']);
            } else {
                $content->roles()->sync([]);
            }
        } catch (\Throwable $e) {
            if ($lockKey !== null) {
                Cache::forget($lockKey);
            }
            throw $e;
        }

        return redirect()->route('induction.contents.index')->with('success', 'Contenido creado correctamente.');
    }

    public function edit(CorporateContent $content)
    {
        $content->load(['roles', 'targetUser']);

        return view('backoffice.induction.content.edit', array_merge(
            $this->formData(),
            ['content' => $content]
        ));
    }

    public function update(Request $request, CorporateContent $content)
    {
        $data = $this->validated($request, $content);

        $payload = $this->buildPayload($request, $data, $content);

        $content->update($payload);

        if ($data['target_type'] === 'roles') {
            $this->syncRoles($content, $data['roles'], true);
        } else {
            $content->roles()->sync([]);
        }

        return redirect()->route('induction.contents.index')->with('success', 'Contenido actualizado correctamente.');
    }

    /**
     * Elimina el contenido. Si ya tiene visualizaciones completadas por usuarios,
     * no se borra: se inactiva para conservar el histórico de cumplimiento.
     */
    public function destroy(CorporateContent $content)
    {
        $hasCompletedViews = $content->userProgress()
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->exists();

        if ($hasCompletedViews) {
            $content->update(['is_active' => false]);

            return redirect()->route('induction.contents.index')
                ->with('success', 'El contenido tiene visualizaciones completadas por usuarios, por lo que fue inactivado en lugar de eliminado.');
        }

        $content->userProgress()->delete();
        $this->deleteStoredFile($content->file_path);
        $content->delete();

        return redirect()->route('induction.contents.index')->with('success', 'Contenido eliminado correctamente.');
    }

    /**
     * Activa o inactiva un contenido sin borrarlo.
     */
    public function toggle(CorporateContent $content)
    {
        $content->update(['is_active' => !$content->is_active]);

        return redirect()->route('induction.contents.index')
            ->with('success', $content->is_active ? 'Contenido activado.' : 'Contenido inactivado.');
    }

    // ------------------------------------------------------------------

    private function getRoles()
    {
        $query = Role::orderBy('name');
        if (auth()->check() && !auth()->user()->hasRole('developer')) {
            $query->where('slug', '!=', 'developer');
        }
        return $query->get();
    }

    private function getUsers()
    {
        $query = User::with('roles')->where('active', 1)->orderBy('name');
        if (auth()->check() && !auth()->user()->hasRole('developer')) {
            $query->whereDoesntHave('roles', function ($q) {
                $q->where('slug', 'developer');
            });
        }
        return $query->get();
    }

    private function formData(): array
    {
        return [
            'subcategories' => DocumentSubcategory::with('category')->orderBy('name')->get(),
            'roles' => $this->getRoles(),
            'users' => $this->getUsers(),
        ];
    }

    /**
     * Sincroniza los roles asignados al contenido, filtrando el rol developer
     * si el usuario autenticado no tiene el rol developer.
     */
    private function syncRoles(CorporateContent $content, array $roleIds, bool $isUpdate = false): void
    {
        $isDeveloper = auth()->check() && auth()->user()->hasRole('developer');

        if (!$isDeveloper) {
            $devRoleIds = Role::where('slug', 'developer')->pluck('id')->toArray();
            $roleIds = array_values(array_diff($roleIds, $devRoleIds));

            // Si estamos editando y el contenido ya tenía el rol developer, lo conservamos
            if ($isUpdate) {
                $existingDevIds = $content->roles()->where('slug', 'developer')->pluck('roles.id')->toArray();
                $roleIds = array_values(array_unique(array_merge($roleIds, $existingDevIds)));
            }
        }

        $content->roles()->sync($roleIds);
        $content->update(['target_role_id' => $roleIds[0] ?? null]);
    }

    /**
     * Valida según el origen del contenido y tipo de destinatario.
     */
    private function validated(Request $request, ?CorporateContent $content = null): array
    {
        $rules = [
            'subcategory_id' => 'required|exists:document_subcategories,id',
            'title' => 'required|string|max:255',
            'type' => 'required|in:pdf,video',
            'source' => 'required|in:file,url',
            'required_time_seconds' => 'required|integer|min:0|max:86400',
            'target_type' => 'required|in:roles,user',
        ];

        if ($request->input('target_type') === 'user') {
            $rules['target_user_id'] = 'required|exists:users,id';
        } else {
            $rules['roles'] = 'required|array|min:1';
            $rules['roles.*'] = 'exists:roles,id';
        }

        if ($request->input('source') === 'url') {
            // Los enlaces externos solo aplican a videos (YouTube / Vimeo)
            $rules['type'] = 'required|in:video';
            $rules['url'] = [
                'required',
                'url',
                'max:500',
                'regex:/^https?:\/\/(www\.|m\.)?(youtube\.com|youtu\.be|youtube-nocookie\.com|vimeo\.com|player\.vimeo\.com)\//i',
            ];
        } else {
            $hasExistingFile = $content && !empty($content->file_path) && $request->input('type') === $content->type;
            $mimes = $request->input('type') === 'pdf' ? 'mimes:pdf' : 'mimes:mp4,webm,ogg,mov';
            $rules['file'] = [$hasExistingFile ? 'nullable' : 'required', 'file', $mimes, 'max:204800']; // 200 MB
        }

        return $request->validate($rules, [
            'url.regex' => 'El enlace debe pertenecer a YouTube o Vimeo.',
            'type.in' => 'Los enlaces externos solo pueden ser de tipo Video.',
            'roles.required' => 'Debe seleccionar al menos un rol destino.',
            'target_user_id.required' => 'Debe seleccionar el usuario específico.',
        ]);
    }

    /**
     * Construye los datos a persistir y procesa el archivo/enlace de forma condicional.
     */
    private function buildPayload(Request $request, array $data, ?CorporateContent $content = null): array
    {
        $isUserTarget = $data['target_type'] === 'user';

        $payload = [
            'subcategory_id' => $data['subcategory_id'],
            'title' => $data['title'],
            'type' => $data['type'],
            'required_time_seconds' => $data['required_time_seconds'],
            'target_user_id' => $isUserTarget ? $data['target_user_id'] : null,
            'target_role_id' => (!$isUserTarget && !empty($data['roles'])) ? $data['roles'][0] : null,
            'is_mandatory' => $request->boolean('is_mandatory'),
            'has_watermark' => $data['type'] === 'pdf' && $request->boolean('has_watermark'),
            'is_active' => $request->boolean('is_active'),
        ];

        if ($data['source'] === 'url') {
            // Enlace externo: guardar URL y eliminar archivo físico previo si existía
            $payload['url'] = $data['url'];
            $payload['file_path'] = null;
            if ($content) {
                $this->deleteStoredFile($content->file_path);
            }
        } else {
            // Archivo físico: almacenar en disco y limpiar la URL
            $payload['url'] = null;
            if ($request->hasFile('file')) {
                $payload['file_path'] = $request->file('file')->store(self::FOLDER . '/' . $data['type'], self::DISK);
                if ($content) {
                    $this->deleteStoredFile($content->file_path);
                }
            } elseif ($content) {
                $payload['file_path'] = $content->file_path;
            }
        }

        return $payload;
    }

    private function deleteStoredFile(?string $path): void
    {
        if (!$path) {
            return;
        }

        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                Storage::disk($disk)->delete($path);
            }
        }
    }
}
