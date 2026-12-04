<script setup>
import { MapPin } from 'lucide-vue-next';
import { useShipmentRoute } from '@/Composables/useShipmentRoute';

const props = defineProps({
  process: { type: Object, required: true },
  tracking: { type: Object, required: true },
});

const {
  originPort, currentLocation, currentEvent, finalDestination,
  arrivalDate, effectiveEtd, isDate, formatDate,
} = useShipmentRoute(() => props.process, () => props.tracking);
</script>

<template>
  <div class="grid grid-cols-1 sm:grid-cols-3 gap-5">
    <div class="min-w-0">
      <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-blue-500/10 border border-blue-500/20 text-[9px] font-black text-blue-400 uppercase tracking-wider">
        {{ $t('Origin') }}
      </span>
      <h4 class="text-sm font-bold text-slate-100 mt-1.5 flex items-center gap-2">
        <MapPin class="w-4 h-4 text-blue-400 shrink-0" />
        <span class="truncate">{{ originPort }}</span>
      </h4>
      <p class="text-[10px] font-bold text-slate-500 font-mono uppercase mt-1">
        {{ $t('ETD') }}: {{ isDate(effectiveEtd) ? formatDate(effectiveEtd) : '—' }}
      </p>
    </div>

    <div class="min-w-0 sm:text-center">
      <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-blue-500/10 border border-blue-500/20 text-[9px] font-black text-blue-400 uppercase tracking-wider">
        {{ $t('Where it is now') }}
      </span>
      <h4 class="text-sm font-bold text-slate-100 mt-1.5 flex items-center gap-2 sm:justify-center">
        <MapPin class="w-4 h-4 text-blue-400 shrink-0" />
        <span class="truncate">{{ currentLocation || $t('Awaiting carrier data') }}</span>
      </h4>
      <p class="text-[10px] font-bold text-slate-500 font-mono uppercase mt-1">
        <template v-if="currentEvent">
          {{ $t(currentEvent.description) }} · {{ formatDate(currentEvent.date) }}
        </template>
        <template v-else>—</template>
      </p>
    </div>

    <div class="min-w-0 sm:text-right">
      <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-emerald-500/10 border border-emerald-500/20 text-[9px] font-black text-emerald-400 uppercase tracking-wider">
        {{ $t('Final destination') }}
      </span>
      <h4 class="text-sm font-bold text-slate-100 mt-1.5 flex items-center gap-2 sm:justify-end">
        <span class="truncate">{{ finalDestination }}</span>
        <MapPin class="w-4 h-4 text-emerald-400 shrink-0" />
      </h4>
      <p class="text-[10px] font-bold text-slate-500 font-mono uppercase mt-1">
        {{ $t('Arrival') }}: {{ isDate(arrivalDate) ? formatDate(arrivalDate) : '—' }}
      </p>
    </div>
  </div>
</template>
