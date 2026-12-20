<x-workspace-layout :business="$business">
    <x-slot name="header">
        <h1 class="text-xl font-semibold text-gray-900">Team</h1>
        <p class="mt-1 text-sm text-gray-500">
            Users who can sign in to {{ $business->name }}, and their access.
            When a user is switched off, their name stays on their entries.
        </p>
    </x-slot>

    <div class="w-full space-y-6 px-4 py-8 sm:px-6 lg:px-8">
        <x-flash />

        <div class="grid gap-6 xl:grid-cols-3">
            {{-- The people, and what they can do. --}}
            <x-panel title="People" class="xl:col-span-2">
                <table class="w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50">
                        <tr>
                            @foreach (['Person', 'Role and access', 'Last signed in'] as $h)
                                <th class="px-4 py-2 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 sm:px-6">{{ $h }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($members as $member)
                            @php($isMe = $member->is(auth()->user()))
                            <tr @class(['bg-gray-50/60 text-gray-500' => ! $member->pivot->is_active])>
                                <td class="px-4 py-3 align-top sm:px-6">
                                    <p class="font-medium {{ $member->pivot->is_active ? 'text-gray-900' : 'text-gray-500' }}">
                                        {{ $member->name }}
                                        @if ($isMe)
                                            <x-badge classes="bg-emerald-50 text-emerald-800 ring-emerald-600/20" class="ml-1">You</x-badge>
                                        @endif
                                    </p>
                                    <p class="text-xs text-gray-500">{{ $member->email }}</p>
                                </td>

                                <td class="px-4 py-3 align-top sm:px-6">
                                    @if ($isMe)
                                        <p class="text-gray-900">{{ $member->pivot->role->label() }}</p>
                                        <p class="text-xs text-gray-500">You cannot change your own role or access.</p>
                                    @else
                                        <form method="POST" action="{{ route('businesses.team.update', [$business, $member]) }}"
                                              class="flex flex-wrap items-center gap-2">
                                            @csrf
                                            @method('PATCH')

                                            <select name="role" aria-label="Role for {{ $member->name }}"
                                                    class="rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                                                @foreach ($roles as $role)
                                                    <option value="{{ $role->value }}" @selected($member->pivot->role === $role) @disabled(! $role->isAvailable() && $member->pivot->role !== $role)>{{ $role->label() }}{{ $role->isAvailable() ? '' : ' (coming soon)' }}</option>
                                                @endforeach
                                            </select>

                                            <select name="is_active" aria-label="Access for {{ $member->name }}"
                                                    class="rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                                                <option value="1" @selected($member->pivot->is_active)>Can sign in</option>
                                                <option value="0" @selected(! $member->pivot->is_active)>Switched off</option>
                                            </select>

                                            <button class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                                                Save
                                            </button>
                                            @if ($member->pivot->role !== \App\Enums\BusinessRole::Owner)
                                            <button type="button" x-data x-on:click="$dispatch('open-modal', 'password-{{ $member->id }}')"
                                                    class="rounded-md px-2 py-2 text-sm font-medium text-emerald-700 hover:text-emerald-900">
                                                Reset password
                                            </button>
                                            @endif
                                        </form>
                                        <x-input-error :messages="$errors->get('member.' . $member->id)" class="mt-2" />

                                        @php($bag = $errors->getBag('password' . $member->id))
                                        <x-modal name="password-{{ $member->id }}" :show="$bag->isNotEmpty()" maxWidth="md" focusable>
                                            <form method="POST" action="{{ route('businesses.team.password', [$business, $member]) }}" class="p-6">
                                                @csrf
                                                @method('PUT')
                                                <h2 class="text-lg font-semibold text-gray-900">New password for {{ $member->name }}</h2>
                                                <p class="mt-2 text-sm text-gray-600">
                                                    {{ $member->name }} will be signed out everywhere and must use this password from now on.
                                                    Give it to them yourself; it is not sent or shown again.
                                                </p>
                                                <div class="mt-4">
                                                    <x-input-label for="password-{{ $member->id }}" value="New password" />
                                                    <x-text-input id="password-{{ $member->id }}" name="password" type="password" class="mt-1 block w-full" required autocomplete="new-password" />
                                                    <x-input-error :messages="$bag->get('password')" class="mt-2" />
                                                </div>
                                                <div class="mt-4">
                                                    <x-input-label for="password-again-{{ $member->id }}" value="Type it again" />
                                                    <x-text-input id="password-again-{{ $member->id }}" name="password_confirmation" type="password" class="mt-1 block w-full" required autocomplete="new-password" />
                                                </div>
                                                <div class="mt-6 flex justify-end gap-2">
                                                    <button type="button" x-on:click="$dispatch('close')"
                                                            class="rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Cancel</button>
                                                    <button class="rounded-md bg-emerald-700 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-800">Set password</button>
                                                </div>
                                            </form>
                                        </x-modal>
                                    @endif
                                </td>

                                <td class="whitespace-nowrap px-4 py-3 align-top text-gray-500 sm:px-6">
                                    {{ $member->last_login_at?->diffForHumans() ?? 'Never' }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="px-6 py-10 text-center text-sm text-gray-500">
                                    No one has a login for this business yet.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </x-panel>

            {{-- Give someone a login. --}}
            <x-panel title="Add a user"
                     description="The user signs in on the login page with this email and password. Give the password to the user yourself.">
                <form method="POST" action="{{ route('businesses.team.store', $business) }}" class="space-y-4 p-4 sm:p-6">
                    @csrf

                    <div>
                        <x-input-label for="name" value="Name" />
                        <x-text-input id="name" name="name" class="mt-1 block w-full" :value="old('name')" required autocomplete="off" />
                        <x-input-error :messages="$errors->get('name')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="email" value="Email" />
                        <x-text-input id="email" name="email" type="email" class="mt-1 block w-full" :value="old('email')" required autocomplete="off" />
                        <x-input-error :messages="$errors->get('email')" class="mt-2" />
                    </div>

                    <div>
                        <x-input-label for="role" value="Role" />
                        <select id="role" name="role" required
                                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-emerald-600 focus:ring-emerald-600">
                            @foreach ($roles as $role)
                                <option value="{{ $role->value }}" @selected(old('role', \App\Enums\BusinessRole::Operator->value) === $role->value) @disabled(! $role->isAvailable())>
                                    {{ $role->label() }}{{ $role->isAvailable() ? '' : ' (coming soon)' }}
                                </option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('role')" class="mt-2" />
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-1 2xl:grid-cols-2">
                        <div>
                            <x-input-label for="password" value="Password" />
                            <x-text-input id="password" name="password" type="password" class="mt-1 block w-full" required autocomplete="new-password" />
                            <x-input-error :messages="$errors->get('password')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="password_confirmation" value="Confirm password" />
                            <x-text-input id="password_confirmation" name="password_confirmation" type="password" class="mt-1 block w-full" required autocomplete="new-password" />
                        </div>
                    </div>

                    <p class="text-xs text-gray-500">
                        If this email already has a login, the user is added here with the existing password.
                        The password above is not used.
                    </p>

                    <button class="w-full rounded-md bg-emerald-700 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-800">
                        Add to team
                    </button>
                </form>
            </x-panel>
        </div>

        {{-- What each role can do, read from the permissions themselves (RoleGuide). --}}
        @php($ready = array_values(array_filter($roles, fn ($role) => $role->isAvailable())))
        <x-panel title="What each role can do" description="✓ can do it · – cannot.">
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="border-b border-gray-200 bg-gray-50">
                        <tr>
                            <th scope="col" class="min-w-[16rem] px-4 py-2 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 sm:px-6">Work</th>
                            @foreach ($ready as $role)
                                <th scope="col" class="whitespace-nowrap px-4 py-2 text-center text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $role->label() }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    @foreach ($abilities as $heading => $lines)
                        <tbody class="divide-y divide-gray-100 border-b border-gray-200 last:border-b-0">
                            <tr class="bg-gray-50">
                                <th scope="colgroup" colspan="{{ count($ready) + 1 }}" class="px-4 py-2 text-left text-sm font-semibold text-gray-900 sm:px-6">{{ $heading }}</th>
                            </tr>
                            @foreach ($lines as $line => $allowed)
                                <tr class="hover:bg-gray-50">
                                    <th scope="row" class="px-4 py-2 text-left font-normal text-gray-700 sm:px-6">{{ $line }}</th>
                                    @foreach ($ready as $role)
                                        @php($can = $allowed[$role->value])
                                        <td class="whitespace-nowrap px-4 py-2 text-center">
                                            @if ($can)
                                                <span class="font-semibold text-emerald-700" aria-hidden="true">✓</span><span class="sr-only">Yes</span>
                                                @if (is_string($can)) <span class="block text-xs text-gray-500">{{ $can }}</span> @endif
                                            @else
                                                <span class="text-gray-400" aria-hidden="true">–</span><span class="sr-only">No</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    @endforeach
                </table>
            </div>

            {{-- Roles whose work is not built yet. --}}
            @foreach ($roles as $role)
                @continue ($role->isAvailable())
                <div class="flex flex-wrap items-center gap-2 border-t border-gray-200 px-4 py-3 text-sm sm:px-6">
                    <span class="font-semibold text-gray-900">{{ $role->label() }}</span>
                    <x-badge classes="bg-amber-50 text-amber-800 ring-amber-600/20">Coming soon</x-badge>
                    <span class="text-gray-600">{{ $role->description() }}</span>
                </div>
            @endforeach
        </x-panel>
    </div>
</x-workspace-layout>
