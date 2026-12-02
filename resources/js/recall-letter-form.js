export function createRecallLetterNumber(template, code, suggested, letterNumber) {
    return {
        agencyCode: code ?? '',
        suggestedNumber: suggested ?? '',
        letterNumber: letterNumber ?? '',
        init() {
            this.refreshNumber();
            this.$watch('agencyCode', () => this.refreshNumber());
        },
        refreshNumber() {
            const followsSuggestion = !this.letterNumber || this.letterNumber === this.suggestedNumber;
            const code = this.agencyCode.trim();
            this.suggestedNumber = code ? template.replace('{agency_code}', () => code) : '';
            if (followsSuggestion) {
                this.letterNumber = this.suggestedNumber;
            }
        },
    };
}

export function createRecallLetterEmployee(employee, memoId, url) {
    return {
        details: employee.details,
        locked: employee.locked,
        staffId: employee.staff_id,
        identifier: '',
        message: '',
        loading: false,
        async lookup() {
            const identifier = this.identifier.trim();
            if (this.loading || !identifier) {
                return;
            }

            this.loading = true;
            this.message = '';
            const form = new FormData(this.$el.closest('form'));
            try {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': form.get('_token'),
                    },
                    body: JSON.stringify({
                        memo_id: memoId,
                        staff_identifier: identifier,
                        date_from: form.get('date_from'),
                        date_to: form.get('date_to'),
                    }),
                });
                if (!response.ok) {
                    this.message = 'Employee lookup is unavailable. Refresh the page or enter the details manually.';
                    return;
                }
                const result = await response.json();
                if (!result.staff_id) {
                    this.message = result.message;
                    return;
                }

                for (const field of Object.keys(this.details)) {
                    const value = result[field] ?? '';
                    if (value || this.locked[field]) {
                        this.details[field] = value;
                    }
                    this.locked[field] = Boolean(value);
                }
                this.staffId = result.staff_id;
                this.identifier = '';
                this.message = 'Employee details loaded. Complete any remaining fields.';
            } catch {
                this.message = 'Employee lookup is unavailable. Refresh the page or enter the details manually.';
            } finally {
                this.loading = false;
            }
        },
    };
}
