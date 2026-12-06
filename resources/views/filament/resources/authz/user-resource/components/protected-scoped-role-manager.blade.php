@php
    $protectedRoleManagers = method_exists($this, 'protectedScopedRoleManagers')
        ? $this->protectedScopedRoleManagers()
        : [];
@endphp

@if ($protectedRoleManagers === [])
    <p class="text-sm text-gray-500">
        No protected scoped ownership roles are currently assigned to this user.
    </p>
@else
    <div class="space-y-4">
        <p class="text-sm text-gray-500">
            Ownership cannot be removed or downgraded directly. Use the subject's authorized ownership transfer workflow.
        </p>

        <div class="grid gap-4 xl:grid-cols-2">
            @foreach ($protectedRoleManagers as $manager)
                <div class="rounded-2xl border border-amber-200 bg-amber-50/60 p-4 dark:border-amber-400/20 dark:bg-amber-400/5">
                    <div class="space-y-3">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">
                                    {{ $manager['title'] }}
                                </h3>
                                <p class="text-xs text-gray-500">
                                    Current protected role: {{ $manager['current_role'] }}
                                </p>
                            </div>
                        </div>

                    </div>
                </div>
            @endforeach
        </div>
    </div>
@endif
