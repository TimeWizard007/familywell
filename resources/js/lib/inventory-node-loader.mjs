// Node's test runner cannot resolve the Vite `@/` alias. Map the two inventory imports the unit tests load.
export async function resolve(specifier, context, nextResolve) {
    if (specifier === '@/lib/shopping') {
        return nextResolve(new URL('./shopping.ts', import.meta.url).href, context);
    }
    if (specifier === '@/lib/i18n') {
        return nextResolve(new URL('./i18n.tsx', import.meta.url).href, context);
    }

    return nextResolve(specifier, context);
}
