

import Alpine from 'alpinejs';
import { createAssignedSdmChart } from './assigned-sdm-chart';
import { createCmcSdmSummary } from './cmc-sdm-summary';
import { createDashboardCharts, createLineManagerDashboardCharts, createWorkflowRoleDashboardCharts } from './dashboard-charts';
import { createSdmConfirmation } from './sdm-confirmation';
import { createBulkMemoSelection } from './bulk-memo-selection';
import { createBulkUserSelection } from './bulk-user-selection';
import { createCmcMemoSelection } from './cmc-memo-selection';
import { createMemoCancellationDialog } from './memo-cancellation-dialog';
import { createContractForm } from './contract-form';
import { createLineSectionsForm } from './line-sections-form';
import { createMemoForm } from './memo-form';
import { createMemoAssessment } from './memo-assessment';
import { createAftCashCheckForm } from './aft-cash-check-form';
import { createSdmActionFeedback } from './sdm-action-feedback';
import { installSdmActionValidation } from './sdm-action-validation';
import { createFeedbackForm } from './feedback-form';
import { createRecallLetterEmployee, createRecallLetterNumber } from './recall-letter-form';
import { preventInputWheelChanges } from './input-wheel-guard';
import { createLoginStationSelect } from './login-station-select';
import { createStationLineFilter } from './station-line-filter';
import { formatLineCode } from './line-code';
import { attachCharacterCount } from './character-count';
import { createColumnFilterDropdown } from './column-filter-dropdown';
import { createSdmTextSuggestions } from './sdm-text-suggestions';
import { createEmployeeHistorySearch } from './employee-history-search';
import { createTableScroll } from './table-scroll';
import { createTableOutput, installTableOutputs } from './table-output';
import { installTablePagination } from './table-pagination';
import { installTableDateSorting, sortDateRows } from './table-date-sorting';

preventInputWheelChanges();

window.Alpine = Alpine;
Alpine.magic('lineCode', () => formatLineCode);
Alpine.magic('sortDates', () => (rows, column, direction) => sortDateRows(rows, (row) => row[column], direction));

Alpine.directive('character-count', (element, bindings, { cleanup }) => {
    cleanup(attachCharacterCount(element));
});

Alpine.data('loginStationSelect', () => createLoginStationSelect());
Alpine.data('stationLineFilter', () => createStationLineFilter());
Alpine.data('columnFilterDropdown', () => createColumnFilterDropdown());
Alpine.data('sdmTextSuggestions', createSdmTextSuggestions);
Alpine.data('employeeHistorySearch', createEmployeeHistorySearch);
Alpine.data('tableScroll', createTableScroll);
Alpine.data('tableOutput', createTableOutput);
Alpine.data('bulkUserSelection', createBulkUserSelection);
Alpine.data('feedbackForm', () => createFeedbackForm());
Alpine.data('recallLetterNumber', createRecallLetterNumber);
Alpine.data('recallLetterEmployee', createRecallLetterEmployee);

Alpine.data('appShell', () => ({
    collapsed: false,
    mobileOpen: false,
    init() {
        this.collapsed = window.localStorage.getItem('sdm-sidebar-collapsed') === 'true';
    },
    toggleSidebar() {
        this.collapsed = !this.collapsed;
        window.localStorage.setItem('sdm-sidebar-collapsed', String(this.collapsed));
    },
}));

Alpine.data('userForm', () => ({
    role: '',
    directStationRoles: [],
    stationRole: '',
    get requiresDirectStation() {
        return this.directStationRoles.includes(this.role);
    },
    init() {
        this.role = this.$el.dataset.role || '';
        this.directStationRoles = JSON.parse(this.$el.dataset.directStationRoles || '[]');
        this.stationRole = this.$el.dataset.stationRole || '';
    },
}));

Alpine.data('contractForm', () => createContractForm());
Alpine.data('lineSectionsForm', () => createLineSectionsForm());

Alpine.data('employeeAutocomplete', () => ({
    candidates: [],
    query: '',
    open: false,
    init() {
        this.candidates = JSON.parse(this.$el.dataset.candidates || '[]');
        this.query = this.$el.dataset.initialValue || '';
    },
    get filteredCandidates() {
        const query = this.query.trim().toLowerCase();

        if (!query) {
            return this.candidates;
        }

        return this.candidates.filter((candidate) => (
            candidate.employee_number.toLowerCase().includes(query)
            || candidate.name.toLowerCase().includes(query)
        ));
    },
    get previewValue() {
        const employeeNumber = this.query.trim();
        const candidate = this.candidates.find((item) => item.employee_number === employeeNumber);

        return candidate ? `${candidate.name}(${candidate.employee_number})` : employeeNumber;
    },
    matches(employeeNumber, name) {
        const query = this.query.trim().toLowerCase();

        return employeeNumber.toLowerCase().includes(query) || name.toLowerCase().includes(query);
    },
    select(employeeNumber) {
        this.query = employeeNumber;
        this.open = false;
    },
    close() {
        this.open = false;
    },
}));

Alpine.data('memoForm', () => createMemoForm());
Alpine.data('memoAssessment', createMemoAssessment);
Alpine.data('aftCashCheckForm', () => createAftCashCheckForm());
Alpine.data('sdmActionFeedback', () => createSdmActionFeedback());

Alpine.data('sdmActionForm', () => createSdmConfirmation());
Alpine.data('bulkMemoSelection', () => createBulkMemoSelection());
Alpine.data('cmcMemoSelection', () => createCmcMemoSelection());
Alpine.data('memoCancellationDialog', () => createMemoCancellationDialog());
Alpine.data('dashboardCharts', (config) => createDashboardCharts(config));
Alpine.data('assignedSdmChart', createAssignedSdmChart);
Alpine.data('lineManagerDashboardCharts', (config) => createLineManagerDashboardCharts(config));
Alpine.data('workflowRoleDashboardCharts', (config) => createWorkflowRoleDashboardCharts(config));
Alpine.data('cmcSdmSummary', createCmcSdmSummary);

Alpine.start();
Alpine.nextTick(() => {
    installSdmActionValidation();
    installTablePagination();
    installTableOutputs();
    installTableDateSorting();
});
