export function confirmCopy(name, args = {}) {
    const tool = String(name || '');
    const safe = args && typeof args === 'object' ? args : {};
    if (tool.endsWith('_delete')) {
        const kind = tool.replace(/_delete$/, '').replace(/_/g, ' ');
        const label = safe.title || safe.name || safe.email || safe.display_name || '';
        const idKey = Object.keys(safe).find((key) => key === 'id' || key.endsWith('_id'));
        const id = idKey ? safe[idKey] : '';
        const who = label ? `“${label}”` : (id ? `#${id}` : 'this');
        return {
            title: 'Delete?',
            label: 'Delete',
            decision: 'delete',
            summary: `Delete ${kind} ${who}?`,
            detail: '',
            hint: 'Nothing is deleted until you press Delete.',
            waiting: 'Waiting for delete confirmation',
        };
    }
    if (['sms_send_admin', 'send_sms', 'sms_rich', 'sms_self', 'sms_user'].includes(tool)) {
        const to = safe.to || safe.phone || safe.number || 'that number';
        return {
            title: 'Send text?',
            label: 'Send',
            decision: 'send',
            summary: `Send a text to ${to}?`,
            detail: safe.body || safe.message || '',
            hint: 'Nothing is sent until you press Send.',
            waiting: 'Waiting to send the text',
        };
    }
    if (tool === 'send_email' || tool === 'email_rich') {
        return {
            title: 'Send email?',
            label: 'Send',
            decision: 'send',
            summary: `Send an email to ${safe.to || 'that address'}?`,
            detail: [safe.subject ? `Subject: ${safe.subject}` : '', safe.body || ''].filter(Boolean).join('\n'),
            hint: 'Nothing is sent until you press Send.',
            waiting: 'Waiting to send the email',
        };
    }
    if (tool === 'openai_generate_image' || tool === 'openai_edit_image') {
        return {
            title: 'Generate image?',
            label: 'Generate',
            decision: 'send',
            summary: 'Generate this image?',
            detail: safe.prompt || safe.name || '',
            hint: 'This uses image credits. Nothing is generated until you press Generate.',
            waiting: 'Waiting to generate the image',
        };
    }
    if (tool === 'update_display') {
        const html = String(safe.html_content || '');
        const text = html.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 180);
        return {
            title: 'Update display?',
            label: 'Update',
            decision: 'send',
            summary: `Update display ${safe.display_name || 'main'}?`,
            detail: text,
            hint: 'The screen does not change until you press Update.',
            waiting: 'Waiting to update the display',
        };
    }
    if (tool === 'call_start' || tool === 'contact_start_opt_in') {
        return {
            title: 'Start call?',
            label: 'Call',
            decision: 'send',
            summary: `Start a call to ${safe.phone_number || safe.phone || safe.to || safe.number || 'this contact'}?`,
            detail: safe.prompt || safe.message || safe.body || safe.say || '',
            hint: 'The call does not start until you press Call.',
            waiting: 'Waiting to start the call',
        };
    }
    return {
        title: 'Confirm?',
        label: 'Continue',
        decision: 'send',
        summary: `Run ${tool}?`,
        detail: '',
        hint: 'Nothing happens until you continue.',
        waiting: 'Waiting for confirmation',
    };
}
