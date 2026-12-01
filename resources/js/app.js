document.addEventListener('DOMContentLoaded', () => {
	window.lucide?.createIcons();

	document.querySelectorAll('[data-confirm]').forEach((form) => {
		form.addEventListener('submit', (event) => {
			if (!window.confirm(form.dataset.confirm)) event.preventDefault();
		});
	});
	document.querySelectorAll('[data-print-page]').forEach((button) => {
		button.addEventListener('click', () => window.print());
	});
	const labEntryForm = document.querySelector('[data-lab-identification-form]');
	if (labEntryForm) {
		const typeSelect = labEntryForm.querySelector('[data-lab-identification-type]');
		const updateLabIdentityFields = () => {
			const selectedType = typeSelect.value;
			labEntryForm.querySelectorAll('[data-identification-fields]').forEach((group) => {
				const active = group.dataset.identificationFields === selectedType;
				group.hidden = !active;
				group.querySelectorAll('input, select, textarea').forEach((input) => {
					input.disabled = !active;
					if (input.dataset.identificationInput) input.required = active;
				});
			});
		};
		typeSelect.addEventListener('change', updateLabIdentityFields);
		updateLabIdentityFields();
	}
	document.querySelectorAll('[data-password-toggle]').forEach((button) => {
		button.addEventListener('click', () => {
			const passwordInput = button.closest('.auth-input-wrap')?.querySelector('input');
			if (!passwordInput) return;

			const isVisible = passwordInput.type === 'text';
			passwordInput.type = isVisible ? 'password' : 'text';
			button.setAttribute('aria-pressed', String(!isVisible));
			button.setAttribute('aria-label', isVisible ? 'Show password' : 'Hide password');
			button.innerHTML = isVisible
				? '<i data-lucide="eye-off" aria-hidden="true"></i>'
				: '<i data-lucide="eye" aria-hidden="true"></i>';
			window.lucide?.createIcons();
		});
	});

	document.querySelector('[data-menu-toggle]')?.addEventListener('click', () => {
		document.querySelector('#sidebar')?.classList.toggle('open');
	});

	const accountRole = document.querySelector('[data-account-role]');
	const memberFields = document.querySelector('[data-member-fields]');
	const visitorFields = document.querySelector('[data-visitor-fields]');
	const updateMemberFields = () => {
		const isCampusMember = ['student', 'faculty', 'staff'].includes(accountRole?.value);
		const isVisitor = accountRole?.value === 'visitor';
		if (memberFields) memberFields.hidden = !isCampusMember;
		memberFields?.querySelectorAll('[name="id_number"], [name="photo"]').forEach((input) => {
			input.required = isCampusMember;
		});
		if (visitorFields) visitorFields.hidden = !isVisitor;
		visitorFields?.querySelectorAll('[name="visitor_contact_number"], [name="visitor_id_type"], [name="visitor_id_number"]').forEach((input) => {
			input.required = isVisitor;
		});
		const department = document.querySelector('[name="department"]');
		if (department) department.required = isCampusMember;
	};
	accountRole?.addEventListener('change', updateMemberFields);
	updateMemberFields();

	const visitorRegistrationForm = document.querySelector('[data-visitor-register]');
	if (visitorRegistrationForm) {
		const officeSelect = visitorRegistrationForm.querySelector('[data-destination-office]');
		const visitDateInput = visitorRegistrationForm.querySelector('[data-visit-date]');
		const officeWarning = visitorRegistrationForm.querySelector('[data-office-warning]');
		const lookupButton = visitorRegistrationForm.querySelector('[data-visitor-lookup]');
		const lookupStatus = visitorRegistrationForm.querySelector('[data-visitor-lookup-status]');
		const updateOfficeWarning = () => {
			const selectedOffice = officeSelect?.selectedOptions[0];
			const visitDate = visitDateInput?.value;
			let isClosed = selectedOffice?.dataset.status !== 'active';

			if (!isClosed && visitDate) {
				const parts = new Intl.DateTimeFormat('en-CA', {
					timeZone: visitorRegistrationForm.dataset.officeTimezone,
					year: 'numeric',
					month: '2-digit',
					day: '2-digit',
					hour: '2-digit',
					minute: '2-digit',
					hourCycle: 'h23',
				}).formatToParts(new Date()).reduce((values, part) => {
					values[part.type] = part.value;
					return values;
				}, {});
				const campusDate = `${parts.year}-${parts.month}-${parts.day}`;
				const campusTime = `${parts.hour}:${parts.minute}`;
				isClosed = visitDate === campusDate
					&& (campusTime < visitorRegistrationForm.dataset.officeOpen || campusTime >= visitorRegistrationForm.dataset.officeClose);
			}

			if (officeWarning) officeWarning.hidden = !officeSelect?.value || !isClosed;
		};

		officeSelect?.addEventListener('change', updateOfficeWarning);
		visitDateInput?.addEventListener('change', updateOfficeWarning);
		updateOfficeWarning();

		lookupButton?.addEventListener('click', async () => {
			const contactNumber = visitorRegistrationForm.elements.contact_number.value.trim();
			if (!contactNumber) {
				visitorRegistrationForm.elements.contact_number.focus();
				if (lookupStatus) lookupStatus.textContent = 'Enter a contact number first.';
				return;
			}

			lookupButton.disabled = true;
			if (lookupStatus) lookupStatus.textContent = 'Looking up visitor…';

			try {
				const response = await fetch(visitorRegistrationForm.dataset.lookupUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						Accept: 'application/json',
						'Content-Type': 'application/json',
						'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
					},
					body: JSON.stringify({ contact_number: contactNumber }),
				});
				const data = await response.json();

				if (!response.ok) {
					if (lookupStatus) lookupStatus.textContent = data.message || 'No matching visitor was found.';
					return;
				}

				visitorRegistrationForm.elements.name.value = data.visitor.name;
				visitorRegistrationForm.elements.id_type.value = data.visitor.id_type;
				visitorRegistrationForm.elements.id_number.value = data.visitor.id_number;
				if (lookupStatus) lookupStatus.textContent = 'Visitor details found and filled in.';
			} catch {
				if (lookupStatus) lookupStatus.textContent = 'Visitor lookup is unavailable. Enter your details manually.';
			} finally {
				lookupButton.disabled = false;
			}
		});
	}

	const occupancyPanel = document.querySelector('[data-occupancy]');
	if (occupancyPanel) {
		const refreshOccupancy = async () => {
			try {
				const url = new URL(occupancyPanel.dataset.dataUrl, window.location.origin);
				url.search = window.location.search;
				const response = await fetch(url, {
					credentials: 'same-origin',
					headers: { Accept: 'application/json' },
				});
				if (!response.ok) throw new Error(`Occupancy refresh failed (${response.status}).`);

				const data = await response.json();
				document.querySelectorAll('[data-occupancy-headcount]').forEach((element) => {
					element.textContent = data.headcount;
				});
				document.querySelectorAll('[data-occupancy-present-count]').forEach((element) => {
					element.textContent = data.presentCount;
				});
				document.querySelectorAll('[data-occupancy-exited-count]').forEach((element) => {
					element.textContent = data.exitedCount;
				});
				const populationByKey = new Map((data.populationBreakdown || []).map((population) => [population.key, population]));
				document.querySelectorAll('[data-occupancy-population-count]').forEach((element) => {
					const population = populationByKey.get(element.dataset.occupancyPopulationCount);
					if (population) element.textContent = Number(population.count).toLocaleString();
				});
				document.querySelectorAll('[data-occupancy-population-limit]').forEach((element) => {
					const population = populationByKey.get(element.dataset.occupancyPopulationLimit);
					if (population) element.textContent = Number(population.capacity).toLocaleString();
				});
				const status = occupancyPanel.querySelector('[data-occupancy-status]');
				if (status) status.textContent = `Live updates every 5 seconds · Updated ${new Date().toLocaleTimeString()}`;
				const formatDate = (value) => {
					const parsedAt = Date.parse(value || '');
					return Number.isFinite(parsedAt) ? new Date(parsedAt).toLocaleString() : '—';
				};
				const emptyMessage = (parent, message) => {
					const empty = document.createElement('div');
					empty.className = 'empty-state';
					const text = document.createElement('strong');
					text.textContent = message;
					empty.append(text);
					parent.append(empty);
				};

				const renderPresence = (selector, records, exited) => {
					const body = occupancyPanel.querySelector(selector);
					if (!body) return;
					body.replaceChildren();

					if (!records.length) {
						const row = document.createElement('tr');
						const cell = document.createElement('td');
						cell.colSpan = exited ? 4 : 5;
						cell.textContent = exited ? 'No exits recorded today.' : 'No one is currently listed.';
						row.append(cell);
						body.append(row);
						return;
					}

					records.forEach((record) => {
						const row = document.createElement('tr');
						const person = document.createElement('td');
						const name = document.createElement('strong');
						name.textContent = record.name || 'Unknown subject';
						const id = document.createElement('small');
						id.textContent = `${record.institutionalId || 'Visitor'}${record.groupSize > 1 ? ` · Group of ${record.groupSize}` : ''}`;
						person.append(name, id);

						const type = document.createElement('td');
						type.textContent = record.memberType
							? `${record.memberType.replaceAll('_', ' ')} · ${record.department || 'No department'}`
							: 'Visitor';
						const gate = document.createElement('td');
						gate.textContent = record.gate || '—';
						const time = document.createElement('td');
						time.textContent = formatDate(record.lastAt);
						row.append(person, type, gate, time);

						if (!exited) {
							const status = document.createElement('td');
							const badge = document.createElement('span');
							badge.className = 'status-pill status-allowed';
							badge.textContent = record.flags?.anomaly ? 'Anomaly · on campus' : 'On campus';
							status.append(badge);
							row.append(status);
						}

						body.append(row);
					});
				};

				renderPresence('[data-presence-list="present"]', data.present, false);
				renderPresence('[data-presence-list="exited"]', data.exited, true);

				const alertList = occupancyPanel.querySelector('[data-occupancy-alert-list]');
				alertList?.replaceChildren();
				if (alertList && !data.alerts.length) {
					emptyMessage(alertList, 'No active alerts');
				}
				data.alerts.forEach((alert) => {
					const item = document.createElement('article');
					item.className = `occupancy-alert occupancy-alert-${alert.priority}`;
					const details = document.createElement('div');
					const priority = document.createElement('span');
					priority.className = `status-pill ${alert.priority === 'critical' ? 'status-denied' : 'status-pending'}`;
					priority.textContent = alert.priority;
					const message = document.createElement('strong');
					message.textContent = alert.message;
					const createdAt = document.createElement('small');
					createdAt.textContent = formatDate(alert.createdAt);
					details.append(priority, message, createdAt);
					const form = document.createElement('form');
					form.method = 'POST';
					form.action = `${occupancyPanel.dataset.alertResolvePrefix}/${alert.id}/resolve`;
					const csrf = document.createElement('input');
					csrf.type = 'hidden';
					csrf.name = '_token';
					csrf.value = document.querySelector('meta[name="csrf-token"]')?.content || '';
					const resolve = document.createElement('button');
					resolve.className = 'button button-quiet button-small';
					resolve.type = 'submit';
					resolve.textContent = 'Resolve';
					form.append(csrf, resolve);
					item.append(details, form);
					alertList?.append(item);
				});

				const terminalList = occupancyPanel.querySelector('[data-occupancy-terminal-list]');
				terminalList?.replaceChildren();
				if (terminalList && !data.terminals.length) emptyMessage(terminalList, 'All terminals are current');
				data.terminals.forEach((terminal) => {
					const row = document.createElement('article');
					row.className = 'terminal-row';
					const icon = document.createElement('span');
					icon.className = `quick-icon ${terminal.pendingScanCount ? 'quick-yellow' : 'quick-blue'}`;
					const monitorIcon = document.createElement('i');
					monitorIcon.dataset.lucide = 'monitor';
					icon.append(monitorIcon);
					const details = document.createElement('span');
					const gate = document.createElement('strong');
					gate.textContent = terminal.gate;
					const seen = document.createElement('small');
					seen.textContent = `${terminal.actor} · Last seen ${formatDate(terminal.lastSeenAt)}`;
					details.append(gate, seen);
					const statusPill = document.createElement('span');
					statusPill.className = `status-pill ${terminal.pendingScanCount ? 'status-pending' : 'status-expired'}`;
					statusPill.textContent = terminal.pendingScanCount ? `${terminal.pendingScanCount} pending` : 'Stale';
					row.append(icon, details, statusPill);
					terminalList?.append(row);
				});

				const closureList = occupancyPanel.querySelector('[data-occupancy-closure-list]');
				closureList?.replaceChildren();
				if (closureList && !data.closures.length) emptyMessage(closureList, 'No closing audit yet');
				data.closures.forEach((closure) => {
					const details = document.createElement('details');
					details.className = 'closure-row';
					const summary = document.createElement('summary');
					const date = document.createElement('strong');
					const parsedDate = Date.parse(`${closure.campusDate}T00:00:00`);
					date.textContent = Number.isFinite(parsedDate) ? new Date(parsedDate).toLocaleDateString() : closure.campusDate;
					const count = document.createElement('span');
					count.className = `status-pill ${closure.pendingCount ? 'status-pending' : 'status-allowed'}`;
					count.textContent = `${closure.pendingCount} still marked present`;
					summary.append(date, count);
					const checked = document.createElement('small');
					checked.textContent = `Checked ${formatDate(closure.checkedAt)}${closure.resetAt ? ` · Reset ${formatDate(closure.resetAt)}` : ' · Reset deferred'}`;
					details.append(summary, checked);
					if (closure.pendingCount) {
						const occupants = document.createElement('ul');
						closure.occupants.forEach((occupant) => {
							const item = document.createElement('li');
							item.textContent = [occupant.name, occupant.institutionalId, occupant.gate, occupant.groupSize > 1 ? `Group of ${occupant.groupSize}` : null].filter(Boolean).join(' · ');
							occupants.append(item);
						});
						details.append(occupants);
					}
					closureList?.append(details);
				});
				window.lucide?.createIcons();
			} catch (error) {
				const status = occupancyPanel.querySelector('[data-occupancy-status]');
				if (status) status.textContent = error.message;
			}
		};

		refreshOccupancy();
		window.setInterval(refreshOccupancy, 5000);
	}

	document.querySelectorAll('[data-qr-token]').forEach((container) => {
		const tokenUrl = container.dataset.tokenUrl;
		const timer = document.querySelector('[data-token-timer]');
		const countdown = document.querySelector('[data-token-countdown]');
		let secondsLeft = 0;
		const tokenWindowSeconds = Number(container.dataset.refreshInterval) || 30;
		let refreshInProgress = false;
		const formatTokenTime = (seconds) => {
			if (seconds >= 3600) return `${Math.floor(seconds / 3600)}h ${Math.floor((seconds % 3600) / 60)}m`;
			if (seconds >= 60) return `${Math.floor(seconds / 60)}m ${seconds % 60}s`;
			return `${seconds}s`;
		};

		const refreshToken = async () => {
			if (refreshInProgress) return;
			refreshInProgress = true;

			try {
				const response = await fetch(tokenUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
				if (!response.ok) throw new Error('Credential is not currently available.');
				const data = await response.json();
				if (!window.QRCode) throw new Error('QR renderer unavailable.');

				container.replaceChildren();
				container.classList.remove('qr-error');
				new window.QRCode(container, {
					text: data.token,
					width: 190,
					height: 190,
					colorDark: '#142f28',
					colorLight: '#ffffff',
					correctLevel: window.QRCode.CorrectLevel.M,
				});
				secondsLeft = Math.min(Number(data.expires_in) || tokenWindowSeconds, tokenWindowSeconds);
				if (timer) timer.style.width = '100%';
				if (countdown) countdown.textContent = `Refreshes in ${formatTokenTime(secondsLeft)}`;
			} catch (error) {
				container.textContent = error.message;
				container.classList.add('qr-error');
				secondsLeft = 5;
				if (countdown) countdown.textContent = 'QR unavailable · retrying in 5 seconds';
			} finally {
				refreshInProgress = false;
			}
		};

		refreshToken();
		window.setInterval(() => {
			if (secondsLeft > 0) secondsLeft -= 1;
			if (timer) timer.style.width = `${Math.max(0, (secondsLeft / tokenWindowSeconds) * 100)}%`;
			if (countdown && secondsLeft > 0) countdown.textContent = `Refreshes in ${formatTokenTime(secondsLeft)}`;
			if (secondsLeft <= 0) refreshToken();
		}, 1000);
	});

	const scannerPanel = document.querySelector('[data-scanner]');
	const scanForm = document.querySelector('#scan-form');
	const resultPanel = document.querySelector('#scan-result');
	const scannerStatus = document.querySelector('[data-scanner-status]');
	const cameraButton = document.querySelector('[data-camera-start]');
	const manualIdForm = document.querySelector('[data-manual-id-form]');
	const gateSelect = document.querySelector('[data-gate-select]');
	const laboratorySelect = document.querySelector('[data-laboratory-select]');
	const officeSelect = document.querySelector('[data-office-select]');
	const walkInForm = document.querySelector('[data-walk-in-form]');
	const zoneAccessLog = document.querySelector('[data-zone-access-log]');
	const zoneLogRows = document.querySelector('[data-zone-log-rows]');
	const zoneLogAlerts = document.querySelector('[data-zone-log-alerts]');
	const zoneLogStatus = document.querySelector('[data-zone-log-status]');
	const guardAlerts = document.querySelector('[data-guard-alerts]');
	let qrScanner = null;
	let cameraRunning = false;
	let scanInProgress = false;
	let denialAudioContext = null;

	const scanContext = () => ({
		laboratoryId: scanForm?.elements.laboratoryId?.value || null,
		officeId: scanForm?.elements.officeId?.value || null,
		safety_checklist: [...(scanForm?.querySelectorAll('[name="safety_checklist[]"]:checked') || [])].map((checkbox) => checkbox.value),
		after_hours_reason: scanForm?.elements.after_hours_reason?.value?.trim() || null,
	});

	const updateSelectedLocation = (select) => {
		const option = select?.selectedOptions[0];
		if (!option || !scanForm?.elements.location) return;
		scanForm.elements.location.value = option.dataset.name || option.textContent.trim();
		if (walkInForm?.elements.office_id && select === officeSelect) {
			walkInForm.elements.office_id.value = select.value;
		}
	};

	laboratorySelect?.addEventListener('change', () => {
		updateSelectedLocation(laboratorySelect);
		refreshZoneAccessLog();
	});
	officeSelect?.addEventListener('change', () => {
		updateSelectedLocation(officeSelect);
		refreshZoneAccessLog();
	});

	const setScannerStatus = (message, mode = '') => {
		if (!scannerStatus) return;
		scannerStatus.textContent = message;
		scannerStatus.className = `scanner-offline-status ${mode}`.trim();
	};

	const currentDeviceId = () => {
		try {
			const savedDeviceId = window.localStorage.getItem('gatepass.scanner.device');
			if (savedDeviceId && /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(savedDeviceId)) {
				return savedDeviceId;
			}
			const deviceId = window.crypto.randomUUID();
			window.localStorage.setItem('gatepass.scanner.device', deviceId);
			return deviceId;
		} catch {
			return window.crypto.randomUUID();
		}
	};

	const deviceId = scannerPanel ? currentDeviceId() : null;
	const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
	const currentGateId = () => gateSelect?.value ? Number(gateSelect.value) : null;


	const showScanResult = (data) => {
		if (!resultPanel) return;
		const verified = data.result === 'verified' || data.allowed === true;
		resultPanel.className = `scan-outcome ${verified ? 'allowed' : 'denied'}`;
		resultPanel.replaceChildren();

		const icon = document.createElement('span');
		icon.className = 'outcome-icon';
		icon.innerHTML = verified ? '<i data-lucide="circle-check"></i>' : '<i data-lucide="circle-x"></i>';
		const banner = document.createElement('strong');
		banner.className = 'outcome-banner';
		banner.textContent = verified ? 'Verified' : 'Denied';
		const message = document.createElement('p');
		message.className = 'eyebrow';
		message.textContent = data.message || (verified ? 'Access verified.' : 'Access denied.');
		resultPanel.append(icon, banner, message);

		if (data.photoUrl) {
			const photo = document.createElement('img');
			photo.className = 'outcome-photo';
			photo.src = data.photoUrl;
			photo.alt = data.memberName ? `Photo of ${data.memberName}` : 'Member photo';
			resultPanel.append(photo);
		}

		const memberName = data.memberName || data.person;
		if (memberName) {
			const person = document.createElement('p');
			person.className = 'outcome-name';
			person.textContent = memberName;
			resultPanel.append(person);
		}
		[data.id_number, data.memberType?.replaceAll('_', ' '), data.department]
			.filter(Boolean)
			.forEach((detail) => {
				const item = document.createElement('span');
				item.className = 'outcome-detail';
				item.textContent = detail;
				resultPanel.append(item);
			});
		if (Array.isArray(data.accessLevel) && data.accessLevel.length) {
			const accessLevel = document.createElement('span');
			accessLevel.className = 'outcome-level';
			accessLevel.textContent = `Access level · ${data.accessLevel.join(', ')}`;
			resultPanel.append(accessLevel);
		}
		if (data.direction) {
			const direction = document.createElement('span');
			direction.className = 'outcome-direction';
			direction.textContent = data.direction;
			resultPanel.append(direction);
		}


		window.lucide?.createIcons();
		if (!verified) playDenialAlert();
	};

	const submitScan = async (token) => {
		if (!scanForm || !token || scanInProgress) return;
		scanInProgress = true;
		scanForm.elements.token.value = token;

		try {


			const scanId = window.crypto.randomUUID();
			const scanPayload = {
				token,
				zone: scanForm.elements.zone.value,
				location: scanForm.elements.location.value.trim(),
				deviceId,
				scanId,
				gateId: currentGateId(),
				...scanContext(),
				supervisor_email: scanForm.elements.supervisor_email?.value || null,
				supervisor_password: scanForm.elements.supervisor_password?.value || null,
				override_reason: scanForm.elements.override_reason?.value || null,
				manual_override: scanForm.elements.manual_override?.checked || false,
			};
			const requestOptions = {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					Accept: 'application/json',
					'Content-Type': 'application/json',
					'X-CSRF-TOKEN': csrfToken,
				},
				body: JSON.stringify(scanPayload),
			};
			let response = await fetch('/scanner/verify', requestOptions);
			let responseData = await response.json();

			if (response.status === 428 && responseData.requiresPhysicalIdCheck) {
				if (window.confirm(responseData.message)) {
					scanPayload.physical_id_check = 'passed';
				} else {
					const failureReason = window.prompt('Access will be denied. Enter the reason the physical ID check failed.');
					if (!failureReason || failureReason.trim().length < 8) {
						showScanResult({ allowed: false, message: 'A physical ID check result and, for failure, a reason of at least 8 characters are required.' });
						return;
					}
					scanPayload.physical_id_check = 'failed';
					scanPayload.physical_id_failure_reason = failureReason.trim();
				}

				response = await fetch('/scanner/verify', {
					...requestOptions,
					body: JSON.stringify(scanPayload),
				});
				responseData = await response.json();
			}

			showScanResult(responseData);
		} catch {
			showScanResult({ result: 'denied', message: 'Scanner could not reach the server. Reconnect and scan the visitor pass again.' });
		} finally {
			scanInProgress = false;
		}
	};

	scanForm?.addEventListener('submit', (event) => {
		event.preventDefault();
		enableAudioAlerts();
		submitScan(scanForm.elements.token.value.trim());
	});

	gateSelect?.addEventListener('change', () => {
		const selectedGate = gateSelect.selectedOptions[0];
		if (selectedGate && scanForm?.elements.location) {
			scanForm.elements.location.value = selectedGate.textContent.trim();
		}

	});

	manualIdForm?.addEventListener('submit', async (event) => {
		event.preventDefault();
		enableAudioAlerts();
		if (!scannerPanel || !currentGateId() || scanInProgress) {
			showScanResult({ result: 'denied', message: 'Select an active gate before recording a manual scan.' });
			return;
		}

		scanInProgress = true;
		const formData = new FormData(manualIdForm);
		try {
			const response = await fetch(scannerPanel.dataset.manualUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					Accept: 'application/json',
					'Content-Type': 'application/json',
					'X-CSRF-TOKEN': csrfToken,
				},
				body: JSON.stringify({
					institutionalId: formData.get('institutionalId'),
					reason: formData.get('reason'),
					gateId: currentGateId(),
					deviceId,
					scanId: window.crypto.randomUUID(),
					supervisor_email: scanForm.elements.supervisor_email?.value || null,
					supervisor_password: scanForm.elements.supervisor_password?.value || null,
					override_reason: scanForm.elements.override_reason?.value || null,
				}),
			});
			showScanResult(await response.json());
			if (response.ok) manualIdForm.reset();
		} catch {
			showScanResult({ result: 'denied', message: 'Manual scan could not reach the server. Reconnect before recording a manual campus transaction.' });
		} finally {
			scanInProgress = false;
		}
	});

	const refreshGuardAlerts = async () => {
		if (!guardAlerts || !scannerPanel?.dataset.gateAlertsUrl) return;
		if (!navigator.onLine) {
			guardAlerts.replaceChildren();
			const offlineNotice = document.createElement('p');
			offlineNotice.className = 'guard-alert guard-alert-high';
			offlineNotice.textContent = 'Live gate alerts are unavailable offline.';
			guardAlerts.append(offlineNotice);
			guardAlerts.hidden = false;
			return;
		}

		try {
			const response = await fetch(scannerPanel.dataset.gateAlertsUrl, {
				credentials: 'same-origin',
				headers: { Accept: 'application/json' },
			});
			if (!response.ok) throw new Error(`Alert refresh failed (${response.status}).`);
			const { alerts } = await response.json();
			guardAlerts.replaceChildren();
			alerts.forEach((alert) => {
				const item = document.createElement('p');
				item.className = `guard-alert guard-alert-${alert.priority}`;
				item.textContent = `${alert.priority.toUpperCase()}: ${alert.message}`;
				guardAlerts.append(item);
			});
			guardAlerts.hidden = alerts.length === 0;
		} catch {
			guardAlerts.replaceChildren();
			const failureNotice = document.createElement('p');
			failureNotice.className = 'guard-alert guard-alert-high';
			failureNotice.textContent = 'Live gate alerts could not be refreshed. Contact the supervisor.';
			guardAlerts.append(failureNotice);
			guardAlerts.hidden = false;
		}
	};

	const refreshZoneAccessLog = async () => {
		if (!scannerPanel?.dataset.zoneLogUrl || !zoneAccessLog || !zoneLogRows) return;
		if (!navigator.onLine) {
			if (zoneLogStatus) zoneLogStatus.textContent = 'Offline · showing last update';
			return;
		}

		const params = new URLSearchParams();
		if (laboratorySelect?.value) params.set('laboratory_id', laboratorySelect.value);
		if (officeSelect?.value) params.set('office_id', officeSelect.value);

		try {
			const response = await fetch(`${scannerPanel.dataset.zoneLogUrl}?${params.toString()}`, {
				credentials: 'same-origin',
				headers: { Accept: 'application/json' },
			});
			if (!response.ok) throw new Error(`Access log refresh failed (${response.status}).`);
			const { logs, alerts = [] } = await response.json();
			zoneLogRows.replaceChildren();

			if (!logs.length) {
				const row = document.createElement('tr');
				const cell = document.createElement('td');
				cell.colSpan = 5;
				cell.className = 'empty-state';
				cell.textContent = 'No access activity yet.';
				row.append(cell);
				zoneLogRows.append(row);
			} else {
				logs.forEach((log) => {
					const row = document.createElement('tr');
					const person = document.createElement('td');
					const name = document.createElement('strong');
					const identifier = document.createElement('small');
					name.textContent = log.name || 'Unknown person';
					identifier.textContent = log.institutionalId || log.identifier || '';
					person.append(name, identifier);
					const location = document.createElement('td');
					location.textContent = [log.laboratory || log.office, log.room].filter(Boolean).join(' · ');
					const direction = document.createElement('td');
					direction.textContent = log.direction || '—';
					const result = document.createElement('td');
					const status = document.createElement('span');
					status.className = `status-pill ${log.result === 'allowed' ? 'status-allowed' : 'status-denied'}`;
					status.textContent = log.result || 'Unknown';
					result.append(status);
					if (log.reason) {
						const reason = document.createElement('small');
						reason.textContent = String(log.reason).replaceAll('_', ' ');
						result.append(reason);
					}
					const time = document.createElement('td');
					time.textContent = log.at ? new Date(log.at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) : '—';
					row.append(person, location, direction, result, time);
					zoneLogRows.append(row);
				});
			}

			if (zoneLogAlerts) {
				zoneLogAlerts.replaceChildren();
				alerts.forEach((alert) => {
					const item = document.createElement('p');
					item.className = 'zone-log-alert';
					item.textContent = alert.message;
					zoneLogAlerts.append(item);
				});
			}
			if (zoneLogStatus) zoneLogStatus.textContent = `Updated ${new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`;
		} catch {
			if (zoneLogStatus) zoneLogStatus.textContent = 'Live access log unavailable';
		}
	};

	refreshZoneAccessLog();
	if (zoneAccessLog) window.setInterval(refreshZoneAccessLog, 10000);

	walkInForm?.addEventListener('submit', async (event) => {
		event.preventDefault();
		const formData = new FormData(walkInForm);
		try {
			const response = await fetch(scannerPanel.dataset.walkInUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					Accept: 'application/json',
					'Content-Type': 'application/json',
					'X-CSRF-TOKEN': csrfToken,
				},
				body: JSON.stringify(Object.fromEntries(formData.entries())),
			});
			const data = await response.json();
			showScanResult(data);
			if (response.ok) {
				walkInForm.reset();
				refreshZoneAccessLog();
			}
		} catch {
			showScanResult({ result: 'denied', message: 'Walk-in approval could not reach the server. Reconnect before approving the visitor.' });
		}
	});

	cameraButton?.addEventListener('click', async () => {
		enableAudioAlerts();
		if (cameraRunning && qrScanner) {
			await qrScanner.stop();
			cameraRunning = false;
			cameraButton.innerHTML = '<i data-lucide="camera"></i>Start camera';
			window.lucide?.createIcons();
			return;
		}

		if (!window.Html5Qrcode) {
			showScanResult({ result: 'denied', message: 'Camera scanner library could not load. Use manual token entry.' });
			return;
		}

		qrScanner ||= new window.Html5Qrcode('qr-reader');
		try {
			const cameras = await window.Html5Qrcode.getCameras();
			const camera = cameras.find((candidate) => /back|rear|environment/i.test(candidate.label)) || cameras[0];
			if (!camera) throw new Error('No camera is available.');
			await qrScanner.start(
				camera.id,
				{ fps: 10, qrbox: { width: 230, height: 230 }, aspectRatio: 1 },
				async (decodedText) => {
					if (cameraRunning && !scanInProgress) {
						cameraRunning = false;
						await qrScanner.stop();
						cameraButton.innerHTML = '<i data-lucide="camera"></i>Start camera';
						window.lucide?.createIcons();
						await submitScan(decodedText);
					}
				},
				() => {},
			);
			cameraRunning = true;
			cameraButton.innerHTML = '<i data-lucide="camera-off"></i>Stop camera';
			window.lucide?.createIcons();
		} catch {
			showScanResult({ result: 'denied', message: 'Camera access is unavailable. Use manual token entry.' });
		}
	});

	if (scannerPanel) {
		setScannerStatus('Online visitor pass verification is ready.', 'success');
		refreshGuardAlerts();
		if (guardAlerts) window.setInterval(refreshGuardAlerts, 15_000);
	}

	const dashboard = document.querySelector('[data-dashboard]');
	if (dashboard) {
		const dashboardStatus = dashboard.querySelector('[data-dashboard-status]');
		const offlineBanner = dashboard.querySelector('[data-dashboard-offline]');
		const emergencyBanner = dashboard.querySelector('[data-dashboard-emergency]');
		const activityBody = dashboard.querySelector('[data-dashboard-activity]');
		const activityWidget = dashboard.querySelector('[data-dashboard-widget="activity"]');
		const layout = dashboard.querySelector('[data-dashboard-layout]');
		const refreshButton = dashboard.querySelector('[data-dashboard-refresh]');
		const saveButton = dashboard.querySelector('[data-dashboard-save]');
		const lowBandwidth = dashboard.querySelector('[data-low-bandwidth]');
		let lastUpdate = new Date();
		let draggedWidget = null;
		let pollingTimer = null;

		try {
			lowBandwidth.checked = localStorage.getItem('gatepass-dashboard-low-bandwidth') === '1';
		} catch {
			lowBandwidth.checked = false;
		}

		const setOffline = () => {
			offlineBanner.hidden = false;
			dashboardStatus.textContent = `Offline · last update ${lastUpdate.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`;
		};

		const renderActivity = (events) => {
			if (!activityBody) return;
			activityBody.replaceChildren();
			if (!events.length) {
				const row = document.createElement('tr');
				const cell = document.createElement('td');
				cell.colSpan = 4;
				cell.className = 'empty-state';
				cell.textContent = 'No access activity yet.';
				row.append(cell);
				activityBody.append(row);
				return;
			}

			events.forEach((event) => {
				const row = document.createElement('tr');
				const person = document.createElement('td');
				const name = document.createElement('strong');
				const identifier = document.createElement('small');
				name.textContent = event.name;
				identifier.textContent = event.identifier || '';
				person.append(name, identifier);
				const area = document.createElement('td');
				area.textContent = `${event.zone} · ${event.location || ''}`;
				const time = document.createElement('td');
				time.textContent = event.at ? new Date(event.at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) : '—';
				const result = document.createElement('td');
				const pill = document.createElement('span');
				pill.className = `status-pill ${event.result === 'allowed' ? 'status-approved' : 'status-denied'}`;
				pill.textContent = event.result;
				result.append(pill);
				row.append(person, area, time, result);
				activityBody.append(row);
			});
		};

		const refreshDashboard = async () => {
			if (!navigator.onLine) {
				setOffline();
				return;
			}

			let response;
			try {
				response = await fetch(dashboard.dataset.dashboardUrl, {
					credentials: 'same-origin',
					headers: { Accept: 'application/json' },
				});
			} catch {
				setOffline();
				return;
			}
			if (!response.ok) {
				dashboardStatus.textContent = `Dashboard refresh failed (${response.status}); showing the last successful update.`;
				return;
			}

			let data;
			try {
				data = await response.json();
			} catch {
				dashboardStatus.textContent = 'Dashboard returned an invalid response; showing the last successful update.';
				return;
			}

			dashboard.querySelectorAll('[data-dashboard-value]').forEach((element) => {
				const value = data[element.dataset.dashboardValue];
				if (value !== null && value !== undefined) element.textContent = Number(value).toLocaleString();
			});
			renderActivity(data.recentEvents || []);
			emergencyBanner.hidden = !data.emergency;
			if (data.emergency) {
				emergencyBanner.textContent = `EMERGENCY ALERT · ${data.emergency.message}`;
			}
			if (activityWidget) activityWidget.hidden = Boolean(data.emergency);
			lastUpdate = data.updatedAt ? new Date(data.updatedAt) : new Date();
			dashboardStatus.textContent = `Updated ${lastUpdate.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`;
			dashboard.querySelectorAll('[data-dashboard-updated]').forEach((element) => {
				element.textContent = lastUpdate.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
			});
			offlineBanner.hidden = true;
		};

		const startPolling = () => {
			window.clearInterval(pollingTimer);
			pollingTimer = null;
			if (!lowBandwidth.checked) pollingTimer = window.setInterval(refreshDashboard, 10000);
		};

		const saveLayout = async () => {
			const widgets = [...layout.querySelectorAll(':scope > [data-dashboard-widget]')].map((widget) => widget.dataset.dashboardWidget);
			saveButton.disabled = true;
			try {
				const response = await fetch(dashboard.dataset.preferencesUrl, {
					method: 'PUT',
					credentials: 'same-origin',
					headers: {
						Accept: 'application/json',
						'Content-Type': 'application/json',
						'X-CSRF-TOKEN': csrfToken,
					},
					body: JSON.stringify({ widgets }),
				});
				const data = await response.json();
				if (!response.ok) throw new Error(data.message || 'Dashboard layout could not be saved.');
				dashboardStatus.textContent = 'Dashboard layout saved.';
			} catch (error) {
				dashboardStatus.textContent = error.message;
			} finally {
				saveButton.disabled = false;
			}
		};

		layout?.querySelectorAll('[data-dashboard-widget]').forEach((widget) => {
			widget.addEventListener('dragstart', () => {
				draggedWidget = widget;
				widget.classList.add('is-dragging');
			});
			widget.addEventListener('dragend', () => {
				widget.classList.remove('is-dragging');
				draggedWidget = null;
			});
			widget.addEventListener('dragover', (event) => event.preventDefault());
			widget.addEventListener('drop', (event) => {
				event.preventDefault();
				if (!draggedWidget || draggedWidget === widget) return;
				const bounds = widget.getBoundingClientRect();
				const before = event.clientY < bounds.top + bounds.height / 2;
				layout.insertBefore(draggedWidget, before ? widget : widget.nextSibling);
			});
		});

		refreshButton?.addEventListener('click', refreshDashboard);
		saveButton?.addEventListener('click', saveLayout);
		lowBandwidth?.addEventListener('change', () => {
			try {
				localStorage.setItem('gatepass-dashboard-low-bandwidth', lowBandwidth.checked ? '1' : '0');
			} catch {
				dashboardStatus.textContent = 'Low-bandwidth preference could not be stored in this browser.';
			}
			startPolling();
			if (!lowBandwidth.checked) refreshDashboard();
		});
		window.addEventListener('online', refreshDashboard);
		window.addEventListener('offline', setOffline);
		refreshDashboard();
		startPolling();
	}
});
