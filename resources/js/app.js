import './bootstrap';
import { bootConfirmModal, confirmModal } from './confirm-modal';
import { bootLeadsGeoMap } from './leads-geo-map';
import { prospectingMap } from './prospecting-map';
import { workflowEditor, workflowValue } from './workflow-editor';

bootConfirmModal();
bootLeadsGeoMap();

// Vite modules run before DOMContentLoaded, when Livewire starts Alpine.
document.addEventListener('alpine:init', () => {
    window.Alpine.data('confirmModal', confirmModal);
    window.Alpine.data('prospectingMap', prospectingMap);
    window.Alpine.data('workflowEditor', workflowEditor);
    window.Alpine.data('workflowValue', workflowValue);
});
