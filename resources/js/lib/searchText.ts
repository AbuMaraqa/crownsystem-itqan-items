/**
 * Text as it is compared in a search box: Arabic without its marks, tatweel and letter variants,
 * so "إعدادات" finds "اعدادات". Shared by the header search and the home quick access.
 */
export function normalizeSearch(text: string): string {
    return text
        .toLowerCase()
        .replace(/[ً-ٰٟـ]/g, '')
        .replace(/[أإآ]/g, 'ا')
        .replace(/ى/g, 'ي')
        .replace(/ة/g, 'ه')
        .trim();
}

/** Every word of the query is somewhere in the text. */
export function matchesSearch(text: string, query: string): boolean {
    const words = normalizeSearch(query).split(/\s+/).filter(Boolean);
    const haystack = normalizeSearch(text);

    return words.every((word) => haystack.includes(word));
}
