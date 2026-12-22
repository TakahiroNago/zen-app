const revealElements = document.querySelectorAll('.welcome-page [data-reveal]');

if (
	revealElements.length > 0
	&& !window.matchMedia('(prefers-reduced-motion: reduce)').matches
	&& 'IntersectionObserver' in window
) {
	document.body.classList.add('motion-ready');

	const revealObserver = new IntersectionObserver((entries, observer) => {
		entries.forEach((entry) => {
			if (entry.isIntersecting) {
				entry.target.classList.add('is-visible');
				observer.unobserve(entry.target);
			}
		});
	}, {
		threshold: 0.12,
		rootMargin: '0px 0px -36px 0px',
	});

	revealElements.forEach((element) => revealObserver.observe(element));
}

const questionForm = document.querySelector('.question-form:not([data-account-settings-form], [data-delete-account-form])');
const plansPanel = document.querySelector('.plans-panel');
const accountMenu = document.querySelector('.account-menu');
const accountPopover = accountMenu?.querySelector('.account-popover');
const accountMenuTrigger = accountMenu?.querySelector('.account-menu-trigger');

document.querySelectorAll('[data-auto-grow]').forEach((textarea) => {
	const resizeTextarea = () => {
		textarea.style.height = 'auto';
		textarea.style.height = `${textarea.scrollHeight}px`;
	};

	textarea.addEventListener('input', resizeTextarea);
	resizeTextarea();
});

document.querySelectorAll('[data-character-count-target]').forEach((input) => {
	const counter = document.getElementById(input.dataset.characterCountTarget);
	const count = counter?.querySelector('[data-character-count]');
	if (!count) {
		return;
	}

	const updateCount = () => {
		count.textContent = String(input.value.length);
		counter.classList.toggle('is-near-limit', input.value.length >= input.maxLength * 0.9);
	};

	input.addEventListener('input', updateCount);
	updateCount();
});

// Hint chips only fill an empty field so they never overwrite what the user has written.
document.querySelectorAll('[data-concern-hint]').forEach((hintButton) => {
	hintButton.addEventListener('click', () => {
		const concernInput = hintButton.form?.querySelector('[data-concern-input]');
		if (!concernInput) {
			return;
		}

		if (concernInput.value.trim() === '') {
			concernInput.value = hintButton.dataset.concernHint;
			concernInput.dispatchEvent(new Event('input', { bubbles: true }));
		}

		concernInput.focus();
	});
});

document.querySelectorAll('[data-concern-input]').forEach((concernInput) => {
	const hintButtons = concernInput.form?.querySelectorAll('[data-concern-hint]') ?? [];
	const updateHintButtons = () => {
		hintButtons.forEach((hintButton) => {
			hintButton.disabled = concernInput.value.trim() !== '';
		});
	};

	concernInput.addEventListener('input', updateHintButtons);
	updateHintButtons();
});

document.querySelectorAll('button[data-requires-input]').forEach((submitButton) => {
	const concernInput = submitButton.form?.querySelector('[data-concern-input]');
	if (!concernInput) {
		return;
	}

	const updateDisabledState = () => {
		if (!submitButton.form.classList.contains('is-submitting')) {
			submitButton.disabled = concernInput.value.trim() === '';
		}
	};

	concernInput.addEventListener('input', updateDisabledState);
	updateDisabledState();
});

document.querySelectorAll('[data-copy-response]').forEach((copyButton) => {
	copyButton.addEventListener('click', async () => {
		const source = document.querySelector(copyButton.dataset.copyResponse);
		const text = source?.innerText.trim() ?? '';

		try {
			if (!text || !window.isSecureContext || !navigator.clipboard) {
				throw new Error('clipboard-unavailable');
			}

			await navigator.clipboard.writeText(text);
			window.showToast(copyButton.dataset.copySuccess);
		} catch {
			window.showToast(copyButton.dataset.copyError, true);
		}
	});
});

document.querySelectorAll('[data-local-date]').forEach((timeElement) => {
	const date = new Date(timeElement.dateTime);

	if (Number.isNaN(date.getTime())) {
		return;
	}

	timeElement.textContent = new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'long' }).format(date);
});

if (accountMenu && accountPopover && accountMenuTrigger) {
	const setAccountMenuOpen = (isOpen) => {
		accountMenu.classList.toggle('is-open', isOpen);
		accountMenuTrigger.setAttribute('aria-expanded', String(isOpen));
	};

	const isAccountMenuOpen = () => accountMenu.classList.contains('is-open');

	accountMenuTrigger.addEventListener('click', () => {
		setAccountMenuOpen(!isAccountMenuOpen());
	});

	document.addEventListener('click', (event) => {
		if (isAccountMenuOpen() && !accountMenu.contains(event.target)) {
			setAccountMenuOpen(false);
		}
	});

	accountMenu.addEventListener('keydown', (event) => {
		if (event.key === 'Escape' && isAccountMenuOpen()) {
			setAccountMenuOpen(false);
			accountMenuTrigger.focus();
		}
	});

	accountMenu.addEventListener('focusout', (event) => {
		if (event.relatedTarget && !accountMenu.contains(event.relatedTarget)) {
			setAccountMenuOpen(false);
		}
	});

	if (plansPanel && isAccountMenuOpen()) {
		window.addEventListener('scroll', () => setAccountMenuOpen(false), { passive: true, once: true });
	}
}

const historySidebar = document.querySelector('[data-history-sidebar]');

if (historySidebar) {
	const historySidebarToggle = document.querySelector('[data-history-sidebar-toggle]');
	// On desktop the sidebar sits beside the page and collapses; below that it is a drawer over the page.
	const desktopSidebarQuery = window.matchMedia('(min-width: 1024px)');
	const isHistoryDrawerOpen = () => document.body.classList.contains('history-sidebar-open');
	const isHistorySidebarOpen = () => (desktopSidebarQuery.matches
		? !document.body.classList.contains('history-sidebar-collapsed')
		: isHistoryDrawerOpen());
	const syncHistorySidebarToggle = () => {
		historySidebarToggle?.setAttribute('aria-expanded', String(isHistorySidebarOpen()));
	};
	const setHistorySidebarOpen = (isOpen) => {
		if (desktopSidebarQuery.matches) {
			document.body.classList.toggle('history-sidebar-collapsed', !isOpen);
			try {
				// The layout reads this before the first paint to keep the sidebar collapsed across pages.
				window.localStorage.setItem('history-sidebar-collapsed', isOpen ? '0' : '1');
			} catch {
				// Without storage the choice only lasts for this page.
			}
		} else {
			document.body.classList.toggle('history-sidebar-open', isOpen);
		}
		syncHistorySidebarToggle();
	};

	desktopSidebarQuery.addEventListener('change', () => {
		document.body.classList.remove('history-sidebar-open');
		syncHistorySidebarToggle();
	});
	syncHistorySidebarToggle();

	historySidebarToggle?.addEventListener('click', () => {
		setHistorySidebarOpen(!isHistorySidebarOpen());
		if (isHistorySidebarOpen()) {
			historySidebar.querySelector('button[data-history-sidebar-close]')?.focus();
		}
	});

	document.querySelectorAll('[data-history-sidebar-close]').forEach((closeControl) => {
		closeControl.addEventListener('click', () => {
			setHistorySidebarOpen(false);
			historySidebarToggle?.focus();
		});
	});

	document.addEventListener('keydown', (event) => {
		if (event.key === 'Escape' && isHistoryDrawerOpen()) {
			setHistorySidebarOpen(false);
			historySidebarToggle?.focus();
		}
	});

	// Links to "#history-sidebar" open the sidebar when it is collapsed or a closed drawer.
	const openHistorySidebarFromHash = () => {
		if (window.location.hash === '#history-sidebar') {
			setHistorySidebarOpen(true);
		}
	};

	window.addEventListener('hashchange', openHistorySidebarFromHash);
	openHistorySidebarFromHash();

	const historyList = historySidebar.querySelector('[data-history-sidebar-list]');
	const historyMore = historySidebar.querySelector('[data-history-sidebar-more]');

	// The list is newest first, so a heading goes in front of the first consultation of each period,
	// by the reader's own clock: today, the seven days before, and everything earlier.
	const startOfToday = new Date();
	startOfToday.setHours(0, 0, 0, 0);
	const startOfWeek = new Date(startOfToday);
	startOfWeek.setDate(startOfWeek.getDate() - 7);
	let lastHistoryGroup = null;

	const addHistoryGroupHeading = (listItem) => {
		const createdAt = new Date(listItem.dataset.createdAt ?? '');
		if (Number.isNaN(createdAt.getTime())) {
			return;
		}

		const group = createdAt >= startOfToday ? 'Today' : createdAt >= startOfWeek ? 'Week' : 'Earlier';
		if (group === lastHistoryGroup) {
			return;
		}

		lastHistoryGroup = group;
		const heading = document.createElement('li');
		heading.className = 'history-sidebar-group';
		heading.textContent = historyList.dataset[`group${group}`];
		listItem.before(heading);
	};

	historyList?.querySelectorAll('li[data-created-at]').forEach(addHistoryGroupHeading);

	if (historyList && historyMore && 'IntersectionObserver' in window) {
		let isLoadingHistory = false;

		const historyObserver = new IntersectionObserver((entries) => {
			if (entries.some((entry) => entry.isIntersecting)) {
				loadMoreHistory();
			}
		}, {
			root: historySidebar.querySelector('[data-history-sidebar-scroll]'),
			rootMargin: '0px 0px 240px 0px',
		});

		const stopLoadingHistory = () => {
			historyObserver.disconnect();
			historyMore.remove();
		};

		const loadMoreHistory = async () => {
			if (isLoadingHistory) {
				return;
			}

			isLoadingHistory = true;

			try {
				const url = new URL(historyMore.dataset.url, window.location.origin);
				url.searchParams.set('offset', historyMore.dataset.nextOffset);
				const response = await fetch(url, {
					headers: { Accept: 'application/json' },
					credentials: 'same-origin',
				});
				if (!response.ok) {
					throw new Error(`History request failed: ${response.status}`);
				}

				const page = await response.json();
				page.items.forEach((item) => {
					const link = document.createElement('a');
					link.className = 'history-sidebar-link';
					link.href = item.url;
					link.textContent = item.concern;

					const listItem = document.createElement('li');
					listItem.dataset.createdAt = item.created_at;
					listItem.append(link);
					historyList.append(listItem);
					addHistoryGroupHeading(listItem);
				});

				if (page.limited_by_plan) {
					historySidebar.querySelector('[data-history-sidebar-limit]')?.removeAttribute('hidden');
				}

				if (page.next_offset === null) {
					stopLoadingHistory();
				} else {
					historyMore.dataset.nextOffset = String(page.next_offset);
					// Re-observing reports the current state again, so a still-visible marker keeps loading.
					historyObserver.unobserve(historyMore);
					historyObserver.observe(historyMore);
				}
			} catch {
				// What is already listed stays; only loading more stops.
				stopLoadingHistory();
			} finally {
				isLoadingHistory = false;
			}
		};

		historyObserver.observe(historyMore);
	}

	const historySearch = historySidebar.querySelector('[data-history-search]');

	if (historySearch) {
		const searchInput = historySearch.querySelector('input[type="search"]');
		const searchResults = historySidebar.querySelector('[data-history-search-results]');
		const searchStatus = historySidebar.querySelector('[data-history-search-status]');
		const searchList = historySidebar.querySelector('[data-history-search-list]');
		const historyScroll = historySidebar.querySelector('[data-history-sidebar-scroll]');
		let activeSearch = null;

		const showSearchResults = (isShown) => {
			searchResults.hidden = !isShown;
			historyScroll.hidden = isShown;
		};

		const renderSearchItem = (item) => {
			const link = document.createElement('a');
			link.className = 'history-sidebar-link';
			link.href = item.url;
			link.textContent = item.concern;

			const date = document.createElement('time');
			date.className = 'history-search-date';
			date.dateTime = item.created_at;
			date.textContent = new Date(item.created_at).toLocaleDateString(document.documentElement.lang);
			link.append(date);

			const listItem = document.createElement('li');
			listItem.append(link);

			return listItem;
		};

		const renderSearchLoading = () => {
			const spinner = document.createElement('span');
			spinner.className = 'history-sidebar-spinner';
			spinner.setAttribute('aria-hidden', 'true');

			const listItem = document.createElement('li');
			listItem.className = 'history-sidebar-more';
			listItem.append(spinner);

			return listItem;
		};

		const searchMessage = (result) => {
			const messages = historySearch.dataset;

			return [
				result.items.length === 0
					? messages.emptyMessage
					: messages.countMessage.replace(':count', String(result.items.length)),
				result.keyword_only ? messages.keywordOnlyMessage : '',
				result.complete ? '' : messages.incompleteMessage,
			].filter((message) => message !== '').join(' ');
		};

		historySearch.addEventListener('submit', async (event) => {
			event.preventDefault();
			if (searchInput.value.trim() === '') {
				return;
			}

			activeSearch?.abort();
			const search = new AbortController();
			activeSearch = search;
			searchStatus.textContent = '';
			searchList.replaceChildren(renderSearchLoading());
			showSearchResults(true);

			try {
				const response = await fetch(historySearch.action, {
					method: 'POST',
					headers: { Accept: 'application/json' },
					body: new FormData(historySearch),
					credentials: 'same-origin',
					signal: search.signal,
				});
				if (response.status === 429) {
					searchList.replaceChildren();
					searchStatus.textContent = historySearch.dataset.limitedMessage;
					return;
				}
				if (!response.ok) {
					throw new Error(`History search failed: ${response.status}`);
				}

				const result = await response.json();
				searchList.replaceChildren(...result.items.map(renderSearchItem));
				searchStatus.textContent = searchMessage(result);
			} catch {
				// An aborted search was replaced by a newer one or cleared by the user.
				if (!search.signal.aborted) {
					searchList.replaceChildren();
					searchStatus.textContent = historySearch.dataset.errorMessage;
				}
			}
		});

		searchInput.addEventListener('input', () => {
			if (searchInput.value === '') {
				activeSearch?.abort();
				showSearchResults(false);
			}
		});
	}
}

const scheduleAutoDismiss = (notice) => {
	window.setTimeout(() => {
		notice.classList.add('is-dismissing');
		window.setTimeout(() => notice.remove(), 250);
	}, 5000);
};

const toastRegions = [...document.querySelectorAll('[data-toast-region]')];
const toastRegion = toastRegions.find((region) => region.hasAttribute('data-account-settings-notice'))
	?? toastRegions[0]
	?? document.createElement('div');

const planChangeDialog = document.querySelector('[data-plan-change-dialog]');

if (planChangeDialog) {
	const planChangeNote = planChangeDialog.querySelector('[data-plan-change-note]');
	const planChangeCancel = planChangeDialog.querySelector('[data-plan-change-cancel]');
	const planChangeConfirm = planChangeDialog.querySelector('[data-plan-change-confirm]');
	const planChangeOptionGroups = [...planChangeDialog.querySelectorAll('[data-plan-change-options]')];
	const planChangeTimingGroups = [...planChangeDialog.querySelectorAll('[data-plan-change-timing]')];
	let pendingPlanChangeForm = null;

	const updatePlanChangeConfirmation = (form) => {
		const confirmationNotes = [];
		if (form.dataset.confirmationNote) {
			confirmationNotes.push(form.dataset.confirmationNote);
		}

		const timingOptions = planChangeDialog.querySelector(
			`[data-plan-change-timing="${form.dataset.planTimingInDialog}"]`,
		);
		const timingOption = timingOptions?.querySelector('input[name="timing"]:checked')
			?? form.querySelector('input[name="timing"]:checked');
		if (timingOption?.dataset.confirmationNote) {
			confirmationNotes.push(timingOption.dataset.confirmationNote);
		}

		const planOptions = planChangeDialog.querySelector(
			`[data-plan-change-options="${form.dataset.planOptionsInDialog}"]`,
		);
		const selectedPlan = planOptions?.querySelector('input[data-plan-dialog-option]:checked');
		if (selectedPlan?.dataset.confirmationNote) {
			confirmationNotes.push(selectedPlan.dataset.confirmationNote);
		}

		if (!form.dataset.planOptionsInDialog) {
			const selectedOption = form.querySelector('input[name="plan"]:checked');
			if (selectedOption?.dataset.confirmationNote) {
				confirmationNotes.push(selectedOption.dataset.confirmationNote);
			}
		}

		if (form.dataset.confirmationPeriodEndLabel && form.dataset.confirmationPeriodEndDate) {
			confirmationNotes.push(`${form.dataset.confirmationPeriodEndLabel}\n${form.dataset.confirmationPeriodEndDate}`);
		}

		planChangeNote.textContent = confirmationNotes.join('\n\n');
	};

	document.querySelectorAll('[data-plan-change-form]').forEach((form) => {
		form.addEventListener('submit', (event) => {
			if (form.dataset.confirmed === 'true') {
				delete form.dataset.confirmed;
				return;
			}

			event.preventDefault();
			pendingPlanChangeForm = form;
			planChangeOptionGroups.forEach((group) => {
				group.hidden = group.dataset.planChangeOptions !== form.dataset.planOptionsInDialog;
			});
			planChangeTimingGroups.forEach((group) => {
				group.hidden = group.dataset.planChangeTiming !== form.dataset.planTimingInDialog;
			});
			updatePlanChangeConfirmation(form);
			planChangeDialog.showModal();
		});
	});

	planChangeDialog.querySelectorAll('input[data-plan-dialog-option]').forEach((option) => {
		option.addEventListener('change', () => {
			if (pendingPlanChangeForm?.dataset.planOptionsInDialog) {
				updatePlanChangeConfirmation(pendingPlanChangeForm);
			}
		});
	});

	planChangeDialog.querySelectorAll('input[data-plan-dialog-timing]').forEach((option) => {
		option.addEventListener('change', () => {
			if (pendingPlanChangeForm) {
				updatePlanChangeConfirmation(pendingPlanChangeForm);
			}
		});
	});

	planChangeCancel.addEventListener('click', () => {
		pendingPlanChangeForm = null;
		planChangeDialog.close();
	});

	planChangeConfirm.addEventListener('click', () => {
		if (!pendingPlanChangeForm) {
			return;
		}

		const form = pendingPlanChangeForm;
		pendingPlanChangeForm = null;
		if (form.dataset.planOptionsInDialog) {
			const planOptions = planChangeDialog.querySelector(
				`[data-plan-change-options="${form.dataset.planOptionsInDialog}"]`,
			);
			const selectedOption = planOptions?.querySelector('input[data-plan-dialog-option]:checked');
			const planInput = form.querySelector('input[name="plan"]');

			if (selectedOption && planInput) {
				planInput.value = selectedOption.value;
			}
		}

		form.dataset.confirmed = 'true';
		planChangeDialog.close();
		form.requestSubmit();
	});
}

if (toastRegions.length === 0) {
	toastRegion.className = 'toast-region';
	toastRegion.setAttribute('data-toast-region', '');
	toastRegion.setAttribute('aria-live', 'polite');
	document.body.append(toastRegion);
} else {
	toastRegions.filter((region) => region !== toastRegion).forEach((region) => {
		while (region.firstChild) {
			toastRegion.append(region.firstChild);
		}

		region.remove();
	});
}

window.showToast = (message, isError = false) => {
	const toast = document.createElement('p');
	toast.className = isError ? 'toast is-error' : 'toast';
	toast.setAttribute('data-auto-dismiss', '');
	toast.setAttribute('role', isError ? 'alert' : 'status');
	toast.textContent = message;
	toastRegion.append(toast);
	scheduleAutoDismiss(toast);
};

document.querySelectorAll('[data-auto-dismiss]').forEach(scheduleAutoDismiss);

const accountSettingsNotice = document.querySelector('[data-account-settings-notice]');

if (accountSettingsNotice) {
	const showNotice = (message, isError = false) => {
		window.showToast(message, isError);
	};

	document.querySelectorAll('[data-account-settings-form]').forEach((form) => {
		form.addEventListener('submit', async (event) => {
			event.preventDefault();

			const submitButton = form.querySelector('button[type="submit"]');
			submitButton.disabled = true;
			form.setAttribute('aria-busy', 'true');

			try {
				const response = await fetch(form.action, {
					method: 'POST',
					body: new FormData(form),
					headers: {
						Accept: 'application/json',
						'X-Requested-With': 'XMLHttpRequest',
					},
					credentials: 'same-origin',
				});
				let data;

				try {
					data = await response.json();
				} catch {
					throw new Error(accountSettingsNotice.dataset.errorMessage);
				}

				if (!response.ok) {
					const firstValidationError = Object.values(data.errors ?? {}).flat()[0];
					throw new Error(firstValidationError ?? data.message ?? accountSettingsNotice.dataset.errorMessage);
				}

				showNotice(data.message);
			} catch (error) {
				showNotice(
					error instanceof Error ? error.message : accountSettingsNotice.dataset.errorMessage,
					true,
				);
			} finally {
				submitButton.disabled = false;
				form.removeAttribute('aria-busy');
			}
		});
	});

	const deleteAccountForm = document.querySelector('[data-delete-account-form]');
	const deleteAccountDialog = document.querySelector('[data-delete-account-dialog]');

	if (deleteAccountForm && deleteAccountDialog) {
		const deleteAccountOpenButton = deleteAccountForm.querySelector('[data-delete-account-open]');
		const deleteAccountPassword = deleteAccountDialog.querySelector('[data-delete-account-password]');
		const deleteAccountError = deleteAccountDialog.querySelector('[data-delete-account-error]');
		const deleteAccountConfirmButton = deleteAccountDialog.querySelector('[data-delete-account-confirm]');

		deleteAccountOpenButton.addEventListener('click', () => {
			deleteAccountError.hidden = true;
			deleteAccountError.textContent = '';
			deleteAccountPassword.value = '';
			deleteAccountDialog.showModal();
			deleteAccountPassword.focus();
		});

		deleteAccountForm.addEventListener('submit', async (event) => {
			event.preventDefault();
			deleteAccountError.hidden = true;
			deleteAccountConfirmButton.disabled = true;
			deleteAccountForm.setAttribute('aria-busy', 'true');

			const verificationData = new FormData(deleteAccountForm);
			verificationData.delete('_method');

			try {
				const response = await fetch(deleteAccountForm.dataset.verifyUrl, {
					method: 'POST',
					body: verificationData,
					headers: {
						Accept: 'application/json',
						'X-Requested-With': 'XMLHttpRequest',
					},
					credentials: 'same-origin',
				});

				if (response.ok) {
					deleteAccountDialog.close();
					deleteAccountForm.submit();
					return;
				}

				let message = accountSettingsNotice.dataset.errorMessage;

				try {
					const data = await response.json();
					message = Object.values(data.errors ?? {}).flat()[0] ?? data.message ?? message;
				} catch {
					// Keep the generic message when the response is not JSON.
				}

				deleteAccountError.textContent = message;
				deleteAccountError.hidden = false;
				deleteAccountPassword.focus();
			} catch {
				deleteAccountError.textContent = accountSettingsNotice.dataset.errorMessage;
				deleteAccountError.hidden = false;
				deleteAccountPassword.focus();
			} finally {
				deleteAccountConfirmButton.disabled = false;
				deleteAccountForm.removeAttribute('aria-busy');
			}
		});

		deleteAccountDialog.querySelector('[data-delete-account-cancel]').addEventListener('click', () => {
			deleteAccountDialog.close();
			deleteAccountPassword.value = '';
			deleteAccountError.hidden = true;
			deleteAccountError.textContent = '';
		});
	}
}

const showSubmittingState = (form) => {
	const submitButton = form.querySelector('button[type="submit"]');
	const submitLabel = form.querySelector('.submit-label');

	if (!submitButton) {
		return;
	}

	form.addEventListener('submit', () => {
		form.classList.add('is-submitting');
		form.setAttribute('aria-busy', 'true');
		submitButton.disabled = true;

		if (!submitLabel) {
			return;
		}

		if (submitButton.dataset.submittingLabel) {
			submitLabel.textContent = submitButton.dataset.submittingLabel;

			return;
		}

		let dotCount = 1;
		submitLabel.textContent = '.';
		window.setInterval(() => {
			dotCount = (dotCount % 3) + 1;
			submitLabel.textContent = '.'.repeat(dotCount);
		}, 400);
	});
};

if (questionForm) {
	const submitButton = questionForm.querySelector('button[type="submit"]');
	const questionInput = questionForm.querySelector('[data-submit-shortcut]');

	// Enter alone is a line break, so a stray Enter never spends a consultation; Ctrl/Cmd+Enter submits.
	questionInput?.addEventListener('keydown', (event) => {
		if (
			event.key !== 'Enter'
			|| !(event.ctrlKey || event.metaKey)
			|| event.isComposing
			|| event.keyCode === 229
		) {
			return;
		}

		event.preventDefault();
		if (submitButton && !submitButton.disabled) {
			questionForm.requestSubmit(submitButton);
		}
	});

	showSubmittingState(questionForm);
}

document.querySelectorAll('form:has(button[data-submitting-label])').forEach((form) => {
	if (form !== questionForm) {
		showSubmittingState(form);
	}
});

const deleteConsultationDialog = document.querySelector('[data-delete-consultation-dialog]');
const deleteConsultationForm = document.querySelector('[data-delete-consultation-form]');

if (deleteConsultationDialog && deleteConsultationForm) {
	deleteConsultationForm.addEventListener('submit', (event) => {
		event.preventDefault();
		deleteConsultationDialog.showModal();
	});

	deleteConsultationDialog.querySelector('[data-delete-consultation-cancel]').addEventListener('click', () => {
		deleteConsultationDialog.close();
	});

	deleteConsultationDialog.querySelector('[data-delete-consultation-confirm]').addEventListener('click', () => {
		deleteConsultationDialog.close();
		// submit() does not fire the submit event, so the dialog is not opened again.
		deleteConsultationForm.submit();
	});
}

// A concern that is being written is kept for this tab, so that leaving the page (to log in, to
// switch the language) does not lose it. It is forgotten once it is answered, and on logging out.
const CONCERN_DRAFT_KEY = 'zen-concern-draft';
const concernDraftInput = document.querySelector('[data-concern-draft]:not(:disabled)');

try {
	if (document.querySelector('[data-clear-concern-draft]')) {
		window.sessionStorage.removeItem(CONCERN_DRAFT_KEY);
	}

	if (concernDraftInput) {
		const draft = window.sessionStorage.getItem(CONCERN_DRAFT_KEY);
		if (concernDraftInput.value === '' && draft) {
			concernDraftInput.value = draft.slice(0, concernDraftInput.maxLength);
			concernDraftInput.dispatchEvent(new Event('input', { bubbles: true }));
		}

		concernDraftInput.addEventListener('input', () => {
			try {
				window.sessionStorage.setItem(CONCERN_DRAFT_KEY, concernDraftInput.value);
			} catch {
				// Without storage the draft only lasts for this page.
			}
		});
	}

	document.querySelectorAll('form[action$="/logout"]').forEach((form) => {
		form.addEventListener('submit', () => {
			try {
				window.sessionStorage.removeItem(CONCERN_DRAFT_KEY);
			} catch {
				// Nothing was kept.
			}
		});
	});
} catch {
	// Storage is unavailable (private mode, blocked): the form simply starts empty.
}

const consultationWaiting = document.querySelector('[data-consultation-waiting]');

if (consultationWaiting) {
	const consultationWaitingStatus = document.querySelector('[data-consultation-waiting-status]');

	document.querySelectorAll('form[data-consultation-form]').forEach((form) => {
		form.addEventListener('submit', () => {
			consultationWaiting.hidden = false;
			if (consultationWaitingStatus) {
				consultationWaitingStatus.textContent = consultationWaitingStatus.dataset.message;
			}
		});
	});

	// Coming back with the browser's Back button can restore this page as it was left: still waiting.
	window.addEventListener('pageshow', (event) => {
		if (event.persisted && !consultationWaiting.hidden) {
			window.location.reload();
		}
	});
}

// Consultations are posted by script so the answer can be shown while it is written; the waiting
// screen above covers the page until the first of it arrives. Whatever the server sends that is
// not a stream is a whole page, exactly what a plain form post would show.
const ANSWER_STREAM_TYPE = 'application/x-ndjson';

const replaceDocument = (html, url) => {
	if (url) {
		window.history.replaceState(null, '', url);
	}

	document.open();
	document.write(html);
	document.close();

	// The window stays the same, so a module that already ran in it is not run again for the new
	// page. Load it under another address to run it once more.
	document.querySelectorAll('script[type="module"][src]').forEach((script) => {
		const rerunUrl = new URL(script.src);
		rerunUrl.searchParams.set('rerun', String(Date.now()));
		import(/* @vite-ignore */ rerunUrl.href);
	});
};

const showAnswerStream = (concern) => {
	const template = document.querySelector('template[data-answer-stream-template]');
	const main = document.querySelector('main.page-content');
	const view = template?.content.firstElementChild?.cloneNode(true);
	if (!view || !main) {
		return null;
	}

	view.querySelector('[data-answer-stream-concern]').textContent = concern;
	document.body.classList.remove('welcome-page');
	main.replaceChildren(view);
	window.scrollTo({ top: 0 });

	return view;
};

const failAnswerStream = (view, message) => {
	const status = view.querySelector('[data-answer-stream-status]');

	view.removeAttribute('aria-busy');
	status.classList.add('is-error');
	status.querySelector('[data-answer-stream-status-text]').textContent = message ?? status.dataset.interruptedMessage;
	view.querySelector('[data-answer-stream-home]').hidden = false;
};

const readAnswerStream = async (response, concern) => {
	const reader = response.body.getReader();
	const decoder = new TextDecoder();
	let view = null;
	let pending = '';

	const handleLine = (line) => {
		if (line.trim() === '') {
			return false;
		}

		const event = JSON.parse(line);
		if (event.type === 'redirect') {
			// The consultation is saved; its own page shows it, as after a plain form post.
			window.location.assign(event.url);

			return true;
		}

		if (event.type === 'page') {
			replaceDocument(event.html);

			return true;
		}

		view ??= showAnswerStream(concern);
		if (!view) {
			return false;
		}

		if (event.type === 'delta') {
			// The server renders the text with the same formatter as the result page.
			view.querySelector('[data-answer-stream-copy]').innerHTML = event.html;

			return false;
		}

		failAnswerStream(view, event.message);

		return true;
	};

	for (;;) {
		const { done, value } = await reader.read();
		pending += decoder.decode(value ?? new Uint8Array(), { stream: !done });

		const lines = pending.split('\n');
		pending = done ? '' : lines.pop();
		for (const line of lines) {
			if (handleLine(line)) {
				return;
			}
		}

		if (done) {
			break;
		}
	}

	// The stream ended without its last event: the connection was lost on the way.
	view ??= showAnswerStream(concern);
	if (view) {
		failAnswerStream(view);
	}
};

if (window.fetch && window.ReadableStream && window.TextDecoder) {
	document.querySelectorAll('form[data-answer-stream]').forEach((form) => {
		form.addEventListener('submit', async (event) => {
			event.preventDefault();

			const body = new FormData(form);
			let response;
			try {
				response = await fetch(form.action, {
					method: 'POST',
					headers: { Accept: `${ANSWER_STREAM_TYPE}, text/html` },
					body,
				});
			} catch {
				// Nothing came back, so post the form the plain way.
				form.submit();

				return;
			}

			try {
				if (response.headers.get('Content-Type')?.startsWith(ANSWER_STREAM_TYPE) && response.body) {
					await readAnswerStream(response, String(body.get('concern') ?? ''));
				} else {
					replaceDocument(await response.text(), response.redirected ? response.url : null);
				}
			} catch {
				const view = document.querySelector('main.page-content > .reading[aria-busy]') ?? showAnswerStream(String(body.get('concern') ?? ''));
				if (view) {
					failAnswerStream(view);
				}
			}
		});
	});
}
