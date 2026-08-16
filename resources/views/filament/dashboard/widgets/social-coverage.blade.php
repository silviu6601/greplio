<x-filament-widgets::widget>
    @php($coverage = $this->coverage())

    <x-filament::section>
        <x-slot name="heading">Social account coverage</x-slot>
        <x-slot name="description">{{ $coverage['locations'] }} locations</x-slot>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-gray-500 dark:text-gray-400">
                        <th class="py-2 pr-4">Location</th>
                        <th class="py-2 pr-4">Google Business</th>
                        <th class="py-2">Facebook</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                    @foreach ($coverage['rows'] as $row)
                        <tr>
                            <td class="py-2 pr-4">{{ $row['location']->name }}</td>
                            <td class="py-2 pr-4">{{ str($row['platforms'][\App\Constants\SocialPlatform::GOOGLE_BUSINESS])->headline() }}</td>
                            <td class="py-2">{{ str($row['platforms'][\App\Constants\SocialPlatform::FACEBOOK])->headline() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
