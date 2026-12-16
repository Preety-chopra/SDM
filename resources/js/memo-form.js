import { createSdmConfirmation } from './sdm-confirmation.js';
import { createStaffLookup } from './staff-lookup.js';

export function createMemoForm() {
    return {
        ...createSdmConfirmation(),
        ...createStaffLookup(),
        get staffNameReadOnly() {
            return ['loading', 'found', 'ambiguous'].includes(this.staffLookupStatus);
        },
        selected: [],
        optionsByType: {},
        serviceType: '',
        contractorId: '',
        contractors: [],
        contractorIdsByServiceType: null,
        contractorContracts: [],
        stationId: '',
        lineCode: '',
        issuanceStations: [],
        stationName: '',
        incidentDate: '',
        restoredContractorId: '',
        contractorManuallySelected: false,
        deficiencyOpen: false,
        bookedShiftFrom: '',
        bookedShiftTo: '',
        actualReportingTime: '',
        attachmentError: '',
        init() {
            this.selected = JSON.parse(this.$el.dataset.selectedDeficiencies || '[]');
            this.optionsByType = JSON.parse(this.$el.dataset.deficiencyOptions || '{}');
            this.serviceType = this.$el.dataset.serviceType || '';
            this.contractorId = this.$el.dataset.contractorId || '';
            this.restoredContractorId = this.contractorId;
            this.contractorManuallySelected = Boolean(this.contractorId);
            this.contractors = JSON.parse(this.$el.dataset.contractors || '[]');
            this.contractorIdsByServiceType = JSON.parse(this.$el.dataset.contractorIdsByServiceType || 'null');
            this.contractorContracts = JSON.parse(this.$el.dataset.contractorContracts || '[]');
            this.stationId = this.$el.dataset.stationId || '';
            this.lineCode = this.$el.dataset.lineCode || '';
            this.issuanceStations = JSON.parse(this.$el.dataset.issuanceStations || '[]');
            this.stationName = this.$el.dataset.stationName || '';
            this.incidentDate = this.$el.dataset.incidentDate || '';
            if (!this.contractorId) {
                this.syncContractor();
            }
            this.bookedShiftFrom = this.$el.dataset.bookedShiftFrom || '';
            this.bookedShiftTo = this.$el.dataset.bookedShiftTo || '';
            this.actualReportingTime = this.$el.dataset.actualReportingTime || '';
            this.initStaffLookup();
        },
        has(type) {
            return this.selected.includes(type);
        },
        get availableIssuanceStations() {
            return this.lineCode ? this.issuanceStations.filter((station) => station.line_code === this.lineCode
                || station.section_code === this.lineCode) : [];
        },
        syncIssuanceStation() {
            if (!this.availableIssuanceStations.some((station) => String(station.id) === String(this.stationId))) {
                this.stationId = '';
            }
            this.syncContractor();
        },
        submitMemo(event) {
            const input = event.currentTarget.elements.namedItem('attachments[]');

            if (input && !this.validateAttachments(input)) {
                event.preventDefault();
                input.reportValidity();
                return;
            }

            this.requestSdmConfirmation(event);
        },
        validateAttachments(input) {
            const files = Array.from(input.files || []);
            const existing = Number(input.dataset.existingAttachments || 0);
            this.attachmentError = '';

            if (existing + files.length > Number(input.dataset.maxFiles)) {
                this.attachmentError = 'A memo can contain no more than five attachments.';
            } else if (files.some((file) => file.size > Number(input.dataset.maxFileSize))) {
                this.attachmentError = 'Each attachment must be 10 MB or smaller.';
            }

            input.setCustomValidity(this.attachmentError);

            return this.attachmentError === '';
        },
        removeDeficiency(type) {
            this.selected = this.selected.filter((selectedType) => selectedType !== type);
        },
        get availableDeficiencies() {
            return this.optionsByType[this.serviceType] || [];
        },
        get matchingContractorIds() {
            if (!this.serviceType || !this.incidentDate) {
                return [];
            }

            return [...new Set(this.contractorContracts
                .filter((contract) => contract.service_type === this.serviceType
                    && (!contract.station_ids || (this.stationId && (contract.station_ids.length === 0
                        || contract.station_ids.map(String).includes(String(this.stationId)))))
                    && contract.effective_from <= this.incidentDate
                    && contract.effective_to >= this.incidentDate)
                .map((contract) => String(contract.contractor_id)))];
        },
        get contractorMappingWarning() {
            if (!this.contractorId || !this.stationId || this.matchingContractorIds.includes(String(this.contractorId))) {
                return '';
            }

            const contractor = this.contractors.find((item) => String(item.id) === String(this.contractorId));
            const stationName = this.$el?.querySelector?.('[name="station_id"]')?.selectedOptions?.[0]?.dataset.stationName
                || this.stationName;

            return contractor && stationName
                ? `The contractor - ${contractor.name} is not mapped with the station - ${stationName}. Are you sure you want to proceed?`
                : '';
        },
        get availableContractors() {
            const ids = this.contractorIdsByServiceType === null
                ? this.matchingContractorIds
                : (this.contractorIdsByServiceType[this.serviceType] || []).map(String);

            return this.contractors.filter((contractor) => ids.includes(String(contractor.id))
                || (this.restoredContractorId && String(contractor.id) === this.restoredContractorId));
        },
        syncContractor({ serviceTypeChanged = false } = {}) {
            this.restoredContractorId = '';
            if (this.contractorIdsByServiceType !== null) {
                const available = this.availableContractors;
                if (!serviceTypeChanged && this.contractorManuallySelected
                    && available.some((contractor) => String(contractor.id) === this.contractorId)) {
                    return;
                }

                this.contractorManuallySelected = false;
                const matches = this.matchingContractorIds;
                const defaultContractor = available.find((contractor) => matches.includes(String(contractor.id)));
                this.contractorId = defaultContractor ? String(defaultContractor.id) : '';
                return;
            }

            const ids = this.availableContractors.map((contractor) => String(contractor.id));
            if (!ids.includes(this.contractorId)) {
                this.contractorId = ids.length === 1 ? ids[0] : '';
            }
        },
        syncSelectedDeficiencies() {
            const availableValues = this.availableDeficiencies.map((option) => option.value);
            this.selected = this.selected.filter((type) => availableValues.includes(type));
            this.deficiencyOpen = false;
        },
        labelFor(type) {
            const option = this.availableDeficiencies.find((candidate) => candidate.value === type)
                || Object.values(this.optionsByType)
                    .flat()
                    .find((candidate) => candidate.value === type);

            return option?.label || type;
        },
        syncBookedShiftTo(startTime) {
            if (!/^([01]\d|2[0-3]):[0-5]\d(?::00)?$/.test(startTime)) {
                this.bookedShiftTo = '';
                return;
            }

            const [hours, minutes] = startTime.split(':').map(Number);
            const endHour = String((hours + 9) % 24).padStart(2, '0');
            this.bookedShiftTo = `${endHour}:${String(minutes).padStart(2, '0')}`;
        },
        get delayLabel() {
            if (!this.bookedShiftFrom || !this.actualReportingTime) {
                return '';
            }

            const minutes = (time) => {
                const [hours, mins] = time.split(':').map(Number);
                return (hours * 60) + mins;
            };
            const delay = Math.max(0, minutes(this.actualReportingTime) - minutes(this.bookedShiftFrom));

            if (delay < 60) {
                return `${delay} ${delay === 1 ? 'minute' : 'minutes'}`;
            }

            const hours = Math.floor(delay / 60);
            const remainingMinutes = delay % 60;
            return `${hours} ${hours === 1 ? 'hour' : 'hours'}${remainingMinutes ? ` ${remainingMinutes} ${remainingMinutes === 1 ? 'minute' : 'minutes'}` : ''}`;
        },
    };
}
