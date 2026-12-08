/**
 * Text as it is compared in a search box: lower case, Arabic without its marks (tashkeel), tatweel
 * and letter variants, Arabic-Indic and Persian digits as Latin ones, so "إعدادات" finds "اعدادات"
 * and "٢٥" finds "25". Shared by every search box and select list in the panel.
 */
export function normalizeSearch(text: string): string {
    return text
        .toLowerCase()
        .replace(/[ؐ-ًؚ-ٰٟـ]/g, '')
        .replace(/[أإآٱ]/g, 'ا')
        .replace(/ى/g, 'ي')
        .replace(/ة/g, 'ه')
        .replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x0660))
        .replace(/[۰-۹]/g, (digit) => String(digit.charCodeAt(0) - 0x06f0))
        .replace(/\s+/g, ' ')
        .trim();
}

/** The words of a query, each normalised: what `matchesWords` looks for. */
export function searchWords(query: string): string[] {
    return normalizeSearch(query).split(' ').filter(Boolean);
}

/** Every word is somewhere in an already normalised text (a list normalises its labels once). */
export function matchesWords(normalizedText: string, words: string[]): boolean {
    return words.every((word) => normalizedText.includes(word));
}

/** Every word of the query is somewhere in the text. */
export function matchesSearch(text: string, query: string): boolean {
    return matchesWords(normalizeSearch(text), searchWords(query));
}

/** The normalised text an option of a list is searched by: its label, and its value (a code) when asked. */
export function optionSearchText(option: { label: string; value: string | number }, withValue = false): string {
    return normalizeSearch(withValue ? `${option.label} ${option.value}` : String(option.label));
}
