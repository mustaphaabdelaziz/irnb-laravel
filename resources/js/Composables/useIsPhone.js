import { readonly, ref } from 'vue';

// "Phone" = viewport below Tailwind's `md` (768 px). Module scope: one listener
// for the whole app, and every component reads the same ref. Components use it
// to render either the phone or the desktop version (v-if), never both.
const query = typeof window !== 'undefined' && window.matchMedia
    ? window.matchMedia('(min-width: 768px)')
    : null;
const isPhone = ref(query ? !query.matches : false);
query?.addEventListener('change', (e) => { isPhone.value = !e.matches; });

export function useIsPhone() {
    return readonly(isPhone);
}
