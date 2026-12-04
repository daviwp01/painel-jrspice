import { computed, toValue } from 'vue';
import {
    formatDate,
    getRemainingDays,
    getShipmentProgress,
    getTrackingStatusLabel,
} from '@/Utils/contracts';

const isDate = (value) =>
    Boolean(value) && !Number.isNaN(new Date(`${String(value).slice(0, 10)}T00:00:00`).getTime());

/**
 * Single source of truth for the shipment route card.
 *
 * Both the contract details tab and the container tracking tab render origin,
 * destination, progress, ETD/ETA and the tracking situation from this composable
 * so the two screens can never drift apart again.
 *
 * @param {import('vue').MaybeRefOrGetter<object|null|undefined>} processSource
 * @param {import('vue').MaybeRefOrGetter<{state?: string, data?: object|null}|null|undefined>} trackingSource
 */
export function useShipmentRoute(processSource, trackingSource) {
    const process = computed(() => toValue(processSource) ?? {});
    const tracking = computed(() => toValue(trackingSource) ?? {});

    const data = computed(() => tracking.value.data ?? null);
    const state = computed(() => tracking.value.state ?? 'idle');

    /** Carrier events in chronological order — they drive position and ETA. */
    const sortedEvents = computed(() => {
        const list = (data.value?.events || []).filter((event) => event.date);
        return [...list].sort((a, b) => new Date(a.date).getTime() - new Date(b.date).getTime());
    });

    /** Where the container is right now: the latest event that already happened. */
    const currentEvent = computed(() => {
        const now = Date.now();
        const past = sortedEvents.value.filter((event) => new Date(event.date).getTime() <= now);
        return past.length ? past[past.length - 1] : null;
    });

    const currentLocation = computed(() => currentEvent.value?.location || null);

    /** Real port when the carrier provides one, otherwise the country it reported,
     *  otherwise the contract's own parties — never an invented port name. */
    const originPort = computed(() =>
        data.value?.origin?.port
        || data.value?.origin?.country
        || process.value.exporter?.country
        || '—');

    /** Final destination: what the carrier declared, else the last port of the history. */
    const finalDestination = computed(() =>
        data.value?.destination?.port
        || sortedEvents.value[sortedEvents.value.length - 1]?.location
        || process.value.importer?.country
        || '—');

    /** When it arrives: declared ETA, else the last upcoming event, else the contract ETA. */
    const arrivalDate = computed(() => {
        if (data.value?.destination?.eta) return data.value.destination.eta;

        const now = Date.now();
        const upcoming = sortedEvents.value.filter((event) => new Date(event.date).getTime() > now);

        return upcoming.length ? upcoming[upcoming.length - 1].date : process.value.eta_date || null;
    });

    /**
     * Dates come from the carrier when it reports them, otherwise from the
     * contract. Using only the contract made the bar sit at 0% even with a live
     * ETA on the screen — and a manual ETD forecast would hide the real
     * embarque date, so the carrier departure wins over the contract too.
     */
    const effectiveEtd = computed(() => data.value?.origin?.departure || process.value.etd_date || null);
    const effectiveEta = computed(() => arrivalDate.value);

    const shipmentProgress = computed(() =>
        getShipmentProgress({
            etd_date: effectiveEtd.value,
            eta_date: effectiveEta.value,
            status: process.value.status,
        }));

    const remainingDays = computed(() =>
        getRemainingDays({ eta_date: effectiveEta.value, status: process.value.status }));

    /**
     * Translation key for the carrier situation — identical wording on every
     * screen: live status while loading is done, a waiting copy while the
     * lookup runs, and the "no data" fallback once it settles.
     */
    const trackingSituationKey = computed(() => {
        if (state.value === 'ok') return getTrackingStatusLabel(data.value?.status);
        if (state.value === 'idle' || state.value === 'loading') return 'Awaiting carrier data';
        return 'No carrier data';
    });

    const vesselName = computed(() => data.value?.vessel?.name || null);
    const voyageNumber = computed(() => data.value?.vessel?.voyage || null);

    return {
        data,
        state,
        isDate,
        sortedEvents,
        currentEvent,
        currentLocation,
        originPort,
        finalDestination,
        arrivalDate,
        effectiveEtd,
        effectiveEta,
        shipmentProgress,
        remainingDays,
        trackingSituationKey,
        vesselName,
        voyageNumber,
        formatDate,
    };
}
