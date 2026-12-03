export function attachCharacterCount(input) {
    const output = input.nextElementSibling.querySelector('[data-characters-left]');
    const update = () => {
        const remaining = Math.max(0, input.maxLength - input.value.length);
        output.textContent = `${remaining.toLocaleString('en-US')} characters left`;
    };

    update();
    input.addEventListener('input', update);
    input.addEventListener('change', update);

    return () => {
        input.removeEventListener('input', update);
        input.removeEventListener('change', update);
    };
}
