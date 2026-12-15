export function formatLineCode(code) {
    return /^[0-9]/.test(code ?? '') ? `L-${code}` : code;
}
