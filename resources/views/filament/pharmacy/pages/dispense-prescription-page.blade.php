<x-filament-panels::page>
    <div class="space-y-6">
        <x-filament::section>
            <x-slot name="heading">Buscar Récipe por Hash o Código QR</x-slot>
            <form wire:submit="lookupPrescription" class="flex flex-col gap-3 sm:flex-row">
                <input
                    type="text"
                    wire:model="searchHash"
                    placeholder="Pegue el hash SHA-256 de 64 caracteres o la URL QR..."
                    class="fi-input block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900"
                />
                <x-filament::button type="submit">
                    Consultar Récipe
                </x-filament::button>
            </form>
        </x-filament::section>

        @if($loadedPrescription)
            <x-filament::section>
                <x-slot name="heading">
                    Récipe #{{ $loadedPrescription->id }} &mdash; {{ $loadedPrescription->pretty_status ?? 'Estado' }}
                </x-slot>

                <div class="grid gap-4 sm:grid-cols-3 text-sm mb-4">
                    <div>
                        <span class="font-semibold text-gray-500">Paciente:</span>
                        <div class="font-bold">
                            {{ trim(($loadedPrescription->patient?->first_name ?? '').' '.($loadedPrescription->patient?->last_name ?? '')) }}
                        </div>
                        <div class="text-xs text-gray-500">{{ $loadedPrescription->patient?->identification }}</div>
                    </div>
                    <div>
                        <span class="font-semibold text-gray-500">Médico Prescriptor:</span>
                        <div class="font-bold">
                            {{ trim(($loadedPrescription->user?->first_name ?? '').' '.($loadedPrescription->user?->last_name ?? '')) }}
                        </div>
                        <div class="text-xs text-gray-500">{{ $loadedPrescription->specialty?->name ?? 'Medicina General' }}</div>
                    </div>
                    <div>
                        <span class="font-semibold text-gray-500">Vigencia:</span>
                        <div class="font-bold">{{ $loadedPrescription->expires_at?->toDateString() ?? 'N/A' }}</div>
                        @if($isControlledPrescription)
                            <span class="inline-block mt-1 rounded bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">
                                Sustancia Controlada (Validación Física)
                            </span>
                        @endif
                    </div>
                </div>

                @if(!empty($ledgerItems))
                    <form wire:submit="submitDispensation" class="space-y-4">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label class="block text-xs font-semibold text-gray-600 mb-1">Nombre de la Farmacia / Sucursal</label>
                                <input type="text" wire:model="pharmacyName" placeholder="Ej. Farmacia Central"
                                       class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900" />
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-gray-600 mb-1">Observaciones de Entrega</label>
                                <input type="text" wire:model="notes" placeholder="Notas opcionales del despacho"
                                       class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900" />
                            </div>
                        </div>

                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-sm border-collapse">
                                <thead>
                                    <tr class="border-b">
                                        <th class="py-2 pr-3">Medicamento</th>
                                        <th class="py-2 px-3 text-right">Prescrito</th>
                                        <th class="py-2 px-3 text-right">Dispensado</th>
                                        <th class="py-2 px-3 text-right">Saldo</th>
                                        <th class="py-2 px-3">Cant. a Entregar</th>
                                        <th class="py-2 pl-3">Lote</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($ledgerItems as $entry)
                                        @php $medId = $entry['medicament_id']; @endphp
                                        <tr class="border-b">
                                            <td class="py-2 pr-3 font-medium">
                                                {{ $entry['active_ingredient'] }}
                                                <div class="text-xs text-gray-500">{{ $entry['type'] }} {{ $entry['concentration'] }}</div>
                                            </td>
                                            <td class="py-2 px-3 text-right">{{ $entry['quantity_prescribed'] }}</td>
                                            <td class="py-2 px-3 text-right">{{ $entry['quantity_dispensed'] }}</td>
                                            <td class="py-2 px-3 text-right font-bold">{{ $entry['quantity_remaining'] }}</td>
                                            <td class="py-2 px-3">
                                                <input type="number" min="0" max="{{ $entry['quantity_remaining'] }}"
                                                       wire:model="quantities.{{ $medId }}"
                                                       class="w-24 rounded border border-gray-300 px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-900" />
                                            </td>
                                            <td class="py-2 pl-3">
                                                <input type="text" wire:model="lots.{{ $medId }}" placeholder="Lote #"
                                                       class="w-32 rounded border border-gray-300 px-2 py-1 text-sm dark:border-gray-700 dark:bg-gray-900" />
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        @php
                            $canDispatch = in_array((int) $loadedPrescription->status, [
                                (int) config('custom.prescription.status_keys.active'),
                                (int) config('custom.prescription.status_keys.partially_dispensed'),
                            ], true);
                        @endphp

                        @if($canDispatch)
                            <div class="flex justify-end">
                                <x-filament::button type="submit" color="success">
                                    Registrar Dispensación por Renglón
                                </x-filament::button>
                            </div>
                        @endif
                    </form>
                @endif
            </x-filament::section>

            @if(!empty($dispensations))
                <x-filament::section>
                    <x-slot name="heading">Historial de Entregas Registradas</x-slot>
                    <div class="space-y-3 text-sm">
                        @foreach($dispensations as $disp)
                            <div class="rounded-lg border p-3 dark:border-gray-700">
                                <div class="flex flex-wrap justify-between gap-2 font-semibold">
                                    <span>{{ $disp['pharmacy_name'] ?: 'Farmacia Autorizada' }} ({{ $disp['mode'] === 'full' ? 'Total' : 'Parcial' }})</span>
                                    <span class="text-xs text-gray-500">{{ $disp['dispensed_at'] }}</span>
                                </div>
                                @if(!empty($disp['dispensed_by']['name']))
                                    <div class="text-xs text-gray-500">Responsable: {{ $disp['dispensed_by']['name'] }}</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </x-filament::section>
            @endif
        @endif
    </div>
</x-filament-panels::page>
