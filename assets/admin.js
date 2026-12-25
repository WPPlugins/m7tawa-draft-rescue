(function () {
	'use strict';
	const all = document.getElementById('m7dr-scan');
	const one = document.getElementById('m7dr-scan-one');
	const stop = document.getElementById('m7dr-stop');
	const result = document.getElementById('m7dr-scan-result');
	if (!all || !one || !stop || !result || typeof m7drScan === 'undefined') return;

	let cancelled = false;
	let running = false;
	let after = 0;
	let processed = 0;
	stop.addEventListener('click', function () { cancelled = true; stop.disabled = true; });

	async function scan(continuous) {
		if (running) return;
		running = true;
		cancelled = false;
		one.disabled = all.disabled = true;
		stop.hidden = false;
		stop.disabled = false;
		try {
			do {
				result.textContent = m7drScan.working + ' ' + processed;
				const data = new URLSearchParams({ action: 'm7dr_scan', nonce: m7drScan.nonce, after: String(after) });
				const response = await fetch(m7drScan.url, { method: 'POST', credentials: 'same-origin', body: data });
				if (!response.ok) throw new Error('scan');
				const json = await response.json();
				if (!json.success || !json.data) throw new Error('scan');
				const next = Number(json.data.next);
				if (!Number.isSafeInteger(next) || next < after || (!json.data.done && next === after)) throw new Error('scan');
				after = next;
				processed += Number(json.data.processed) || 0;
				if (json.data.done) {
					result.textContent = m7drScan.finished;
					window.location.reload();
					return;
				}
				if (continuous && !cancelled) await new Promise(resolve => window.setTimeout(resolve, 150));
			} while (continuous && !cancelled);
			result.textContent = cancelled ? m7drScan.cancelled : m7drScan.partial + ' ' + processed;
		} catch (error) {
			result.textContent = m7drScan.failed;
		} finally {
			running = false;
			one.disabled = all.disabled = false;
			stop.hidden = true;
		}
	}
	one.addEventListener('click', function () { scan(false); });
	all.addEventListener('click', function () { scan(true); });
}());
