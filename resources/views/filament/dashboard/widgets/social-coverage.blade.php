<x-filament-widgets::widget>
    @php
        $coverage = $this->coverage();
        $socialAccountsUrl = \App\Filament\Dashboard\Resources\SocialDestinations\SocialDestinationResource::getUrl(
            'index',
            [],
            true,
            'dashboard',
            tenant: Filament::getTenant(),
        );
    @endphp

    <x-filament::section>
        <x-slot name="heading">Social account coverage</x-slot>
        <x-slot name="description">{{ $coverage['locations'] }} locations</x-slot>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-gray-500 dark:text-gray-400">
                        <th class="py-2 pr-4">Location</th>
                        <th class="py-2 pr-4">Reviews</th>
                        <th class="py-2 pr-4">Google Connection</th>
                        <th class="py-2 pr-4">Posting</th>
                        <th class="py-2 pr-4">Replies</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                    @foreach ($coverage['rows'] as $row)
                        <tr>
                            <td class="py-2 pr-4">{{ $row['location']->name }}</td>
                            <td class="py-2 pr-4">{{ str($row['reviews'])->headline() }}</td>
                            <td class="py-2 pr-4">
                                <a href="{{ $socialAccountsUrl }}" class="text-teal-700 hover:underline dark:text-teal-300">
                                    {{ str($row['google'])->headline() }}
                                </a>
                            </td>
                            <td class="py-2 pr-4">{{ str($row['posting'])->headline() }}</td>
                            <td class="py-2 pr-4">{{ str($row['replies'])->headline() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
