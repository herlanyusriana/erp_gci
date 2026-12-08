<?php

namespace App\Http\Controllers;

use App\Models\ForkliftOperator;
use App\Models\Role;
use App\Models\User;
use App\Services\ForkliftSessionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class ForkliftOperatorController extends Controller
{
    public function __construct(
        private readonly ForkliftSessionService $sessionService,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ForkliftOperator::class);

        $search = trim((string) $request->query('search', ''));
        $isActive = $request->query('is_active', '');

        $operators = ForkliftOperator::query()
            ->with(['user:id,name,email,is_active,apk_only', 'activeUsageLog.forklift:id,code,name'])
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function ($sub) use ($like): void {
                    $sub->where('phone', 'ilike', $like)
                        ->orWhere('notes', 'ilike', $like)
                        ->orWhereHas('user', fn ($uq) => $uq->where('name', 'ilike', $like)->orWhere('email', 'ilike', $like));
                });
            })
            ->when($isActive !== '' && in_array($isActive, ['1', '0', 'true', 'false'], true), function ($q) use ($isActive): void {
                $q->where('is_active', in_array($isActive, ['1', 'true'], true));
            })
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $canManage = $request->user()?->hasPermission('forklift.operator_manage') ?? false;
        $canCreateUser = $request->user()?->hasPermission('user.create') ?? false;

        $availableUsers = $canManage
            ? User::query()
                ->where('is_active', true)
                ->whereDoesntHave('forkliftOperator')
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'apk_only'])
            : collect();

        return Inertia::render('Master/ForkliftOperator/Index', [
            'operators' => $operators,
            'availableUsers' => $availableUsers,
            'canCreateUser' => $canCreateUser,
            'filters' => [
                'search' => $search,
                'is_active' => (string) $isActive,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', ForkliftOperator::class);

        $accountMode = (string) $request->input('account_mode', 'existing');
        if (! in_array($accountMode, ['existing', 'new'], true)) {
            $accountMode = 'existing';
        }

        if ($accountMode === 'new') {
            Gate::authorize('create', User::class);
        }

        $rules = [
            'account_mode' => ['nullable', 'string', Rule::in(['existing', 'new'])],
            'phone' => ['nullable', 'string', 'max:30'],
            'is_active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];

        if ($accountMode === 'new') {
            $rules['name'] = ['required', 'string', 'max:255'];
            $rules['email'] = ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')];
            $rules['password'] = ['required', 'confirmed', Password::defaults()];
        } else {
            $rules['user_id'] = [
                'required',
                'integer',
                'exists:users,id',
                Rule::unique('forklift_operators', 'user_id')->whereNull('deleted_at'),
            ];
        }

        $validated = $request->validate($rules);

        DB::transaction(function () use ($validated, $accountMode, $request): void {
            $operatorRole = Role::query()->where('name', 'forklift-operator')->firstOrFail();
            $isActive = (bool) ($validated['is_active'] ?? true);

            if ($accountMode === 'new') {
                $user = User::create([
                    'name' => trim($validated['name']),
                    'email' => strtolower(trim($validated['email'])),
                    'password' => Hash::make($validated['password']),
                    'is_active' => $isActive,
                    'apk_only' => true,
                    'email_verified_at' => now(),
                ]);
                $user->roles()->sync([$operatorRole->id]);
            } else {
                /** @var User $user */
                $user = User::query()->findOrFail((int) $validated['user_id']);
                $user->roles()->syncWithoutDetaching([$operatorRole->id]);
            }

            ForkliftOperator::create([
                'user_id' => $user->id,
                'phone' => isset($validated['phone']) ? trim((string) $validated['phone']) ?: null : null,
                'is_active' => $isActive,
                'notes' => isset($validated['notes']) ? trim((string) $validated['notes']) ?: null : null,
                'created_by' => $request->user()?->id,
                'updated_by' => $request->user()?->id,
            ]);
        });

        return back()->with('success', __('Operator forklift berhasil didaftarkan.'));
    }

    public function update(Request $request, ForkliftOperator $forkliftOperator): RedirectResponse
    {
        Gate::authorize('update', $forkliftOperator);

        $validated = $request->validate([
            'phone' => ['nullable', 'string', 'max:30'],
            'is_active' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $newActive = (bool) $validated['is_active'];

        if (! $newActive && $forkliftOperator->activeUsageLog()->exists()) {
            return back()->with('error', __('Operator sedang memiliki sesi aktif. Tutup sesi unit terlebih dahulu.'));
        }

        $forkliftOperator->update([
            'phone' => isset($validated['phone']) ? trim((string) $validated['phone']) ?: null : null,
            'is_active' => $newActive,
            'notes' => isset($validated['notes']) ? trim((string) $validated['notes']) ?: null : null,
            'updated_by' => $request->user()?->id,
        ]);

        if (! $newActive && $forkliftOperator->user !== null) {
            $forkliftOperator->user->tokens()->delete();

            $roleNames = $forkliftOperator->user->roles()->pluck('name')->all();
            if ($roleNames === ['forklift-operator']) {
                $forkliftOperator->user->update(['is_active' => false]);
            }
        } elseif ($newActive && $forkliftOperator->user !== null && ! $forkliftOperator->user->is_active) {
            $roleNames = $forkliftOperator->user->roles()->pluck('name')->all();
            if ($roleNames === ['forklift-operator']) {
                $forkliftOperator->user->update(['is_active' => true]);
            }
        }

        return back()->with('success', __('Data operator berhasil diperbarui.'));
    }

    public function destroy(ForkliftOperator $forkliftOperator): RedirectResponse
    {
        Gate::authorize('delete', $forkliftOperator);

        if ($forkliftOperator->activeUsageLog()->exists()) {
            return back()->with('error', __('Operator sedang memiliki sesi aktif dan tidak dapat dihapus.'));
        }

        $forkliftOperator->user?->tokens()->delete();
        $forkliftOperator->delete();

        return back()->with('success', __('Operator forklift berhasil dihapus.'));
    }
}
