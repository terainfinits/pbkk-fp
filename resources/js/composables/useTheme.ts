// Fitur: Tema terang/gelap
import { ref } from 'vue';

const read = () => typeof document !== 'undefined' && document.documentElement.dataset.theme === 'light';

export const isLight = ref(read());

export function toggleTheme() {
    isLight.value = !isLight.value;
    const theme = isLight.value ? 'light' : 'dark';
    document.documentElement.dataset.theme = theme;
    try {
        localStorage.setItem('ide-theme', theme);
    } catch {
        // penyimpanan diblokir: tema hanya berlaku sampai halaman dimuat ulang
    }
}

export function defineIdeThemes(monaco: any) {
    for (const [name, base, bg] of [['my-custom-dark', 'vs-dark', '#0b0f1a'], ['my-custom-light', 'vs', '#f3f4f6']]) {
        monaco.editor.defineTheme(name, {
            base,
            inherit: true,
            rules: [],
            colors: {
                'editor.background': bg,
                'diffEditor.insertedTextBackground': '#10b98120',
                'diffEditor.removedTextBackground': '#ef444420',
            },
        });
    }
}
