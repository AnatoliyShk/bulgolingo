import { ref } from 'vue'
import { usePage } from '@inertiajs/vue3'

const theme = ref(
    typeof localStorage !== 'undefined'
        ? (localStorage.getItem('theme') || 'dark')
        : 'dark'
)

// cc--darkmode is how vanilla-cookieconsent picks its palette, so the consent
// modals follow the toggle instead of sitting light against a dark page.
function applyTheme(value) {
    const html = document.documentElement
    if (value === 'dark') {
        html.classList.add('dark')
        html.classList.remove('light')
    } else {
        html.classList.remove('dark')
        html.classList.add('light')
    }
    html.classList.toggle('cc--darkmode', value === 'dark')
}

// On the SSR server the theme is per request, read from the cookie the server
// shares as a prop, since a module-level ref there would be shared by every
// visitor. The cookie mirrors localStorage so the browser hydrates the same.
export function useTheme() {
    if (import.meta.env.SSR) {
        return { theme: ref(usePage().props.theme ?? 'dark'), toggleTheme() {} }
    }

    function toggleTheme() {
        theme.value = theme.value === 'dark' ? 'light' : 'dark'
        localStorage.setItem('theme', theme.value)
        document.cookie = `theme=${theme.value};path=/;max-age=31536000;samesite=lax`
        applyTheme(theme.value)
    }

    // Ensure DOM matches state on first use
    applyTheme(theme.value)

    return { theme, toggleTheme }
}
