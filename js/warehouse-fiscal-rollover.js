(() => {
    const form = document.getElementById('warehouse-fiscal-rollover');
    const closingYear = document.getElementById('fiscal-closing-year');
    const nextYear = document.getElementById('fiscal-next-year');
    const progress = document.getElementById('fiscal-rollover-progress');
    const result = document.getElementById('fiscal-rollover-result');
    const submit = form.querySelector('button[type="submit"]');
    const messageInterval = 3000;

    closingYear.addEventListener('input', () => {
        nextYear.textContent = closingYear.validity.valid ? Number(closingYear.value) + 1 : '–';
    });

    function showResult(type, message) {
        result.className = type === 'success' ? 'alert alert-success' : 'alert alert-danger';
        result.textContent = message;
        result.hidden = false;
    }

    function addProgress(message) {
        const item = document.createElement('li');
        item.textContent = message;
        progress.appendChild(item);
        progress.hidden = false;
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (submit.disabled || !window.confirm(`Uzavrieť rok ${closingYear.value} a otvoriť obdobie ${nextYear.textContent}?`)) {
            return;
        }

        const body = new FormData(form);
        submit.disabled = true;
        closingYear.disabled = true;
        progress.textContent = '';
        addProgress('Spúšťam uzávierku skladu.');
        result.hidden = true;
        let outcome;
        const messages = [];
        let lastMessageTime = performance.now();
        let messageTimer = null;

        function scheduleMessage() {
            if (messageTimer !== null || messages.length === 0) {
                return;
            }
            const delay = Math.max(0, messageInterval - (performance.now() - lastMessageTime));
            messageTimer = setTimeout(() => {
                messageTimer = null;
                const {type, message} = messages.shift();
                lastMessageTime = performance.now();
                if (type === 'progress') {
                    addProgress(message);
                } else {
                    showResult(type, message);
                }
                scheduleMessage();
            }, delay);
        }

        function showError(message) {
            outcome = 'error';
            clearTimeout(messageTimer);
            showResult(outcome, message);
        }

        function consume(line) {
            if (outcome || !line.trim()) {
                return;
            }
            const update = JSON.parse(line);
            if (update.type === 'error') {
                showError(update.message);
                return;
            }
            if (update.type === 'success') {
                outcome = 'success';
            }
            messages.push(update);
            scheduleMessage();
        }

        try {
            const response = await fetch(form.action, {method: 'POST', body});
            if (!response.ok) {
                showError(response.status === 403
                    ? 'Na uzávierku nemáte oprávnenie alebo platnosť formulára vypršala. Obnovte stránku.'
                    : 'Uzávierku sa nepodarilo spustiť. Obnovte stránku.');
                return;
            }

            if (response.body && response.body.getReader) {
                const reader = response.body.getReader();
                const decoder = new TextDecoder();
                let pending = '';
                for (let chunk = await reader.read(); !chunk.done; chunk = await reader.read()) {
                    pending += decoder.decode(chunk.value, {stream: true});
                    const lines = pending.split('\n');
                    pending = lines.pop();
                    lines.forEach(consume);
                }
                consume(pending + decoder.decode());
            } else {
                (await response.text()).split('\n').forEach(consume);
            }
            if (!outcome) {
                throw new Error('Missing rollover result');
            }
        } catch {
            if (!outcome) {
                showError('Nepodarilo sa overiť výsledok uzávierky. Obnovte stránku a skontrolujte posledný uzavretý rok.');
            }
        } finally {
            if (outcome !== 'success') {
                submit.disabled = false;
                closingYear.disabled = false;
            }
        }
    });

    submit.disabled = false;
})();
