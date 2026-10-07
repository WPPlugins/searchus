/**
 * Setup Wizard — Phase A (Activation) + Phase B (Settings Tour).
 *
 * Depends on: Driver.js (IIFE build → window.driver), fwSiWizard (wp_localize_script).
 * ES5 only — no const/let, arrow functions, or template literals.
 */
(function () {
	'use strict';

	if ( typeof fwSiWizard === 'undefined' ) {
		return;
	}

	var cfg   = fwSiWizard;
	var state = cfg.state || {};
	var i18n  = cfg.i18n || {};
	var i18nA = i18n.phaseA || {};
	var i18nB = i18n.phaseB || {};
	var i18nBSteps = ( i18nB.steps && i18nB.steps.length ) ? i18nB.steps : [];

	/** Set while a Phase B Driver tour is open (destroy before restart / duplicate start). */
	var fwSiActivePhaseBDriver = null;

	/** When true, onDestroyStarted must not persist step (replacing tour; state already saved). */
	var fwSiPhaseBSkipDestroyPersist = false;

	/* ── helpers ─────────────────────────────────────────── */

	function saveState( partial, cb ) {
		var data = new FormData();
		data.append( 'action', 'fw_si_wizard_save_state' );
		data.append( 'nonce', cfg.stateNonce );
		Object.keys( partial ).forEach( function ( k ) {
			data.append( k, String( partial[k] ) );
		});
		fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( res && res.success && res.data && res.data.state ) {
					state = res.data.state;
				}
				if ( typeof cb === 'function' ) {
					cb( res );
				}
			} )
			.catch( function () {
				if ( typeof cb === 'function' ) {
					cb( null );
				}
			} );
	}

	function getDriverInstance() {
		if ( typeof window.driver === 'undefined' || typeof window.driver.js === 'undefined' ) {
			return null;
		}
		var driverFn = window.driver.js.driver;
		if ( typeof driverFn !== 'function' ) {
			return null;
		}
		return driverFn;
	}

	function fwSiSettingsAreLocked() {
		var lockBar = document.querySelector( '.fw-si-lock-bar' );
		return !!( lockBar && lockBar.classList.contains( 'is-locked' ) );
	}

	/* ==========================================================
	   PHASE A — Activation flow (unactivated state)
	========================================================== */

	/* ── Welcome modal (centered overlay) ─────────────── */

	function showWelcomeModal() {
		if ( document.getElementById( 'fw-si-wizard-overlay' ) ) {
			return;
		}

		var overlay = document.createElement( 'div' );
		overlay.id = 'fw-si-wizard-overlay';
		overlay.className = 'fw-si-wizard-overlay';

		var modal = document.createElement( 'div' );
		modal.className = 'fw-si-wizard-modal';

		var header = document.createElement( 'div' );
		header.className = 'fw-si-wizard-modal__header';
		var h2 = document.createElement( 'h2' );
		h2.textContent = i18n.welcomeTitle || '';
		header.appendChild( h2 );

		var body = document.createElement( 'div' );
		body.className = 'fw-si-wizard-modal__body';
		var p1 = document.createElement( 'p' );
		p1.textContent = i18n.welcomeIntro || '';
		var p2 = document.createElement( 'p' );
		var strong = document.createElement( 'strong' );
		strong.textContent = i18n.welcomeQuestion || '';
		p2.appendChild( strong );
		body.appendChild( p1 );
		body.appendChild( p2 );

		var actions = document.createElement( 'div' );
		actions.className = 'fw-si-wizard-modal__actions';
		var btnKey = document.createElement( 'button' );
		btnKey.type = 'button';
		btnKey.className = 'button button-primary';
		btnKey.id = 'fw-si-wizard-has-key';
		btnKey.textContent = i18n.btnHasKey || '';
		var btnReg = document.createElement( 'button' );
		btnReg.type = 'button';
		btnReg.className = 'button';
		btnReg.id = 'fw-si-wizard-need-register';
		btnReg.textContent = i18n.btnNeedRegister || '';
		actions.appendChild( btnKey );
		actions.appendChild( btnReg );

		var footer = document.createElement( 'div' );
		footer.className = 'fw-si-wizard-modal__footer';
		var btnSkip = document.createElement( 'button' );
		btnSkip.type = 'button';
		btnSkip.className = 'button-link';
		btnSkip.id = 'fw-si-wizard-dismiss';
		btnSkip.textContent = i18n.skipWizard || '';
		footer.appendChild( btnSkip );

		modal.appendChild( header );
		modal.appendChild( body );
		modal.appendChild( actions );
		modal.appendChild( footer );

		overlay.appendChild( modal );
		document.body.appendChild( overlay );

		document.getElementById( 'fw-si-wizard-has-key' ).addEventListener( 'click', function () {
			removeOverlay();
			saveState( { phase: 'a', step: 3 }, function () {
				highlightLicenseKey();
			} );
		} );

		document.getElementById( 'fw-si-wizard-need-register' ).addEventListener( 'click', function () {
			removeOverlay();
			saveState( { phase: 'a', step: 1 }, function () {
				highlightRegisterForm();
			} );
		} );

		document.getElementById( 'fw-si-wizard-dismiss' ).addEventListener( 'click', function () {
			removeOverlay();
		} );
	}

	/**
	 * X on a walkthrough step. Continue later keeps the current step.
	 * Exit forever sets dismissed so boot does not reopen the tour.
	 */
	function askLeaveSetup( onLater, onForever ) {
		if ( document.getElementById( 'fw-si-wizard-leave' ) ) {
			return;
		}
		var overlay = document.createElement( 'div' );
		overlay.id = 'fw-si-wizard-leave';
		overlay.className = 'fw-si-wizard-overlay';
		var modal = document.createElement( 'div' );
		modal.className = 'fw-si-wizard-modal';
		var header = document.createElement( 'div' );
		header.className = 'fw-si-wizard-modal__header';
		var h2 = document.createElement( 'h2' );
		h2.textContent = i18n.leaveTitle || '';
		header.appendChild( h2 );
		var body = document.createElement( 'div' );
		body.className = 'fw-si-wizard-modal__body';
		var p = document.createElement( 'p' );
		p.textContent = i18n.leaveBody || '';
		body.appendChild( p );
		var actions = document.createElement( 'div' );
		actions.className = 'fw-si-wizard-modal__actions';
		var later = document.createElement( 'button' );
		later.type = 'button';
		later.className = 'button button-primary';
		later.textContent = i18n.leaveLater || '';
		var forever = document.createElement( 'button' );
		forever.type = 'button';
		forever.className = 'button';
		forever.textContent = i18n.leaveForever || '';
		actions.appendChild( later );
		actions.appendChild( forever );
		modal.appendChild( header );
		modal.appendChild( body );
		modal.appendChild( actions );
		overlay.appendChild( modal );
		document.body.appendChild( overlay );
		later.addEventListener( 'click', function () {
			if ( overlay.parentNode ) {
				overlay.parentNode.removeChild( overlay );
			}
			if ( onLater ) {
				onLater();
			}
		} );
		forever.addEventListener( 'click', function () {
			if ( overlay.parentNode ) {
				overlay.parentNode.removeChild( overlay );
			}
			saveState( { dismissed: true }, function () {
				if ( onForever ) {
					onForever();
				}
			} );
		} );
	}

	function removeOverlay() {
		var el = document.getElementById( 'fw-si-wizard-overlay' );
		if ( el ) {
			el.parentNode.removeChild( el );
		}
	}

	/* ── Phase A Driver.js highlights ─────────────────── */

	function makeHighlighter( opts ) {
		var driverFn = getDriverInstance();
		if ( !driverFn ) {
			return null;
		}
		var d = driverFn( {
			animate: true,
			overlayOpacity: 0.55,
			stagePadding: 12,
			stageRadius: 8,
			allowClose: false,
			disableActiveInteraction: false,
			popoverClass: 'fw-si-wizard-popover'
		} );

		var target = document.querySelector( opts.element );
		if ( target ) {
			target.scrollIntoView( { behavior: 'smooth', block: 'center' } );
		}

		setTimeout( function () {
			d.highlight( {
				element: opts.element,
				popover: {
					title: opts.title,
					description: opts.description,
					side: opts.side || 'right',
					align: opts.align || 'start',
					showButtons: [ 'close' ],
					onCloseClick: function () {
						askLeaveSetup(
							function () {
								d.destroy();
							},
							function () {
								d.destroy();
							}
						);
					}
				}
			} );
		}, 400 );

		return d;
	}

	function highlightRegisterForm() {
		var d = makeHighlighter( {
			element: '#fw-si-register-form',
			title: i18nA.registerTitle || '',
			description: i18nA.registerDesc || ''
		} );
		if ( d ) {
			hookRegisterSuccess( d );
		}
	}

	function highlightLicenseKey() {
		var d = makeHighlighter( {
			element: '#fw-si-activate-form',
			title: i18nA.licenseTitle || '',
			description: i18nA.licenseDesc || ''
		} );
		if ( d ) {
			hookActivateSuccess( d );
		}
	}

	function showCheckEmailState() {
		var d = makeHighlighter( {
			element: '#fw-si-verify-code-panel',
			title: i18nA.checkEmailTitle || '',
			description: i18nA.checkEmailDesc || ''
		} );
		if ( d ) {
			hookVerifyAdvancesToLicense( d );
		}
	}

	/**
	 * After the 6-digit code verifies, the API key field is filled in.
	 * Move the highlight onto Activate. Activation itself still starts Phase B.
	 */
	function hookVerifyAdvancesToLicense( driverInstance ) {
		var verifyMsg = document.getElementById( 'fw-si-verify-code-message' );
		var keyInput = document.getElementById( 'fw_si_license_key' );
		if ( !verifyMsg ) {
			return;
		}
		var observer = new MutationObserver( function () {
			var key = keyInput ? String( keyInput.value || '' ).replace( /^\s+|\s+$/g, '' ) : '';
			if ( !verifyMsg.classList.contains( 'notice-success' ) || key === '' ) {
				return;
			}
			observer.disconnect();
			if ( driverInstance ) {
				driverInstance.destroy();
			}
			saveState( { phase: 'a', step: 3 }, function () {
				highlightLicenseKey();
			} );
		} );
		observer.observe( verifyMsg, { attributes: true, attributeFilter: [ 'class' ] } );
	}

	/* ── Hooks into existing form handlers ────────────── */

	function hookRegisterSuccess( driverInstance ) {
		var msgEl = document.getElementById( 'fw-si-register-message' );
		if ( !msgEl ) {
			return;
		}

		var observer = new MutationObserver( function () {
			if ( msgEl.classList.contains( 'notice-success' ) ) {
				observer.disconnect();
				if ( driverInstance ) {
					driverInstance.destroy();
				}
				saveState( { phase: 'a', step: 3 }, function () {
					showCheckEmailState();
				} );
			}
		} );

		observer.observe( msgEl, { attributes: true, attributeFilter: [ 'class' ] } );
	}

	function hookActivateSuccess( driverInstance ) {
		var msgEl = document.getElementById( 'fw-si-activate-message' );
		if ( !msgEl ) {
			return;
		}

		var observer = new MutationObserver( function () {
			if ( msgEl.classList.contains( 'notice-success' ) ) {
				observer.disconnect();
				saveState( { phase: 'b', step: 0 } );
			}
		} );

		observer.observe( msgEl, { attributes: true, attributeFilter: [ 'class' ] } );
	}

	/* ==========================================================
	   PHASE B — Settings tour (activated state)
	========================================================== */

	/**
	 * Click a subtab link to switch the visible panel.
	 * Mirrors the plugin's own tab-switching behaviour.
	 */
	function switchTab( subtabValue ) {
		var tab = document.querySelector( '#lock-drawer-tabs > a.nav-tab[data-subtab="' + subtabValue + '"]' );
		if ( tab ) {
			tab.click();
		}
	}

	/**
	 * Settings-area tour step: switch to the right panel and highlight the main nav tab only.
	 * Driver positions the popover — no synthetic overlay rect or per-frame overrides.
	 */
	function makeTabStep( subtabValue, popoverTitle, popoverDescription ) {
		return {
			activateSubtab: subtabValue,
			element: function () {
				switchTab( subtabValue );
				return document.querySelector( '#lock-drawer-tabs > a.nav-tab[data-subtab="' + subtabValue + '"]' );
			},
			popover: {
				title: popoverTitle,
				description: popoverDescription,
				side: 'top',
				align: 'center'
			}
		};
	}

	function removeLegacyWizardAnchor() {
		var anchor = document.getElementById( 'fw-si-wizard-spotlight-anchor' );
		if ( anchor && anchor.parentNode ) {
			anchor.parentNode.removeChild( anchor );
		}
	}

	/**
	 * Driver setConfig replaces the whole config; merge so steps and other options stay intact.
	 */
	function fwSiMergeDriverConfig( driverInst, patch ) {
		if ( !driverInst || typeof driverInst.getConfig !== 'function' || typeof driverInst.setConfig !== 'function' ) {
			return;
		}
		var cur = driverInst.getConfig();
		var next = {};
		var k;
		for ( k in cur ) {
			if ( Object.prototype.hasOwnProperty.call( cur, k ) ) {
				next[k] = cur[k];
			}
		}
		for ( k in patch ) {
			if ( Object.prototype.hasOwnProperty.call( patch, k ) ) {
				next[k] = patch[k];
			}
		}
		driverInst.setConfig( next );
	}

	/**
	 * #lock-drawer .fw-drawer-body opens over ~720ms (max-height/padding). Driver measures the tab
	 * before that finishes unless we keep refreshing until the tab position stabilizes.
	 */
	var fwSiTabLayoutPollSerial = 0;
	var fwSiTabTourDeferGen = 0;

	function fwSiPollTabLayoutAndRefresh( driverInst, subtabValue, maxMs ) {
		if ( !driverInst || typeof driverInst.refresh !== 'function' ) {
			return;
		}
		fwSiTabLayoutPollSerial++;
		var mySerial = fwSiTabLayoutPollSerial;
		var start = Date.now();
		var lastTop = null;
		var stableTicks = 0;
		var needStable = 5;
		var intervalMs = 50;

		function tick() {
			if ( mySerial !== fwSiTabLayoutPollSerial ) {
				return;
			}
			var tabEl = document.querySelector( '#lock-drawer-tabs > a.nav-tab[data-subtab="' + subtabValue + '"]' );
			if ( !tabEl ) {
				driverInst.refresh();
				return;
			}
			driverInst.refresh();
			var top = tabEl.getBoundingClientRect().top;
			if ( lastTop !== null && Math.abs( top - lastTop ) < 1 ) {
				stableTicks++;
			} else {
				stableTicks = 0;
			}
			lastTop = top;
			if ( stableTicks >= needStable ) {
				driverInst.refresh();
				return;
			}
			if ( Date.now() - start >= maxMs ) {
				driverInst.refresh();
				return;
			}
			window.setTimeout( tick, intervalMs );
		}

		window.requestAnimationFrame( function () {
			window.requestAnimationFrame( tick );
		} );
	}

	/** Driver only listens to window scroll; refresh stage when nested areas (drawer, wp-body) scroll. */
	var fwSiPhaseBScrollRefresh = [];

	function fwSiDetachPhaseBScrollRefresh() {
		for ( var i = 0; i < fwSiPhaseBScrollRefresh.length; i++ ) {
			fwSiPhaseBScrollRefresh[i].node.removeEventListener( 'scroll', fwSiPhaseBScrollRefresh[i].fn );
		}
		fwSiPhaseBScrollRefresh = [];
	}

	function fwSiAttachPhaseBScrollRefresh( driverInst ) {
		fwSiDetachPhaseBScrollRefresh();
		var selectors = [
			'#lock-drawer .fw-drawer-body',
			'#wpbody-content',
			'.interface-interface-skeleton__content'
		];
		function onNestedScroll() {
			if ( driverInst && typeof driverInst.refresh === 'function' ) {
				driverInst.refresh();
			}
		}
		var usedNodes = [];
		for ( var s = 0; s < selectors.length; s++ ) {
			var node = document.querySelector( selectors[s] );
			if ( !node ) {
				continue;
			}
			var dup = false;
			for ( var u = 0; u < usedNodes.length; u++ ) {
				if ( usedNodes[u] === node ) {
					dup = true;
					break;
				}
			}
			if ( dup ) {
				continue;
			}
			usedNodes.push( node );
			node.addEventListener( 'scroll', onNestedScroll, { passive: true } );
			fwSiPhaseBScrollRefresh.push( { node: node, fn: onNestedScroll } );
		}
	}

	function fwSiPhaseBStepLine( index, key ) {
		var row = i18nBSteps[ index ];
		if ( !row || typeof row[ key ] !== 'string' ) {
			return '';
		}
		return row[ key ];
	}

	function startPhaseB() {
		var driverFn = getDriverInstance();
		if ( !driverFn ) {
			return;
		}

		if ( fwSiActivePhaseBDriver && typeof fwSiActivePhaseBDriver.destroy === 'function' ) {
			fwSiPhaseBSkipDestroyPersist = true;
			try {
				fwSiActivePhaseBDriver.destroy();
			} catch ( err ) {}
			fwSiActivePhaseBDriver = null;
			fwSiPhaseBSkipDestroyPersist = false;
		}

		removeLegacyWizardAnchor();

		var steps = [
			{
				element: '#fw-si-lock-toggle',
				popover: {
					title: fwSiPhaseBStepLine( 0, 'title' ),
					description: fwSiPhaseBStepLine( 0, 'description' ),
					side: 'bottom',
					align: 'start',
					onNextClick: function ( el, step, ctx ) {
						if ( fwSiSettingsAreLocked() ) {
							var unlockBtn = document.getElementById( 'fw-si-lock-toggle' );
							if ( unlockBtn ) {
								unlockBtn.click();
							}
							return;
						}
						var dr = ctx && ctx.driver;
						if ( dr && dr.hasNextStep && dr.hasNextStep() && dr.moveNext ) {
							dr.moveNext();
						}
					}
				}
			},
			{
				element: '.fw-si-save-btn',
				popover: {
					title: fwSiPhaseBStepLine( 1, 'title' ),
					description: fwSiPhaseBStepLine( 1, 'description' ),
					side: 'left',
					align: 'start'
				}
			},
			makeTabStep(
				'crawl-settings',
				fwSiPhaseBStepLine( 2, 'title' ),
				fwSiPhaseBStepLine( 2, 'description' )
			),
			makeTabStep(
				'ranking-settings',
				fwSiPhaseBStepLine( 3, 'title' ),
				fwSiPhaseBStepLine( 3, 'description' )
			),
			makeTabStep(
				'intent-settings',
				fwSiPhaseBStepLine( 4, 'title' ),
				fwSiPhaseBStepLine( 4, 'description' )
			),
			makeTabStep(
				'lock-serp',
				fwSiPhaseBStepLine( 5, 'title' ),
				fwSiPhaseBStepLine( 5, 'description' )
			),
			makeTabStep(
				'smart-404s',
				fwSiPhaseBStepLine( 6, 'title' ),
				fwSiPhaseBStepLine( 6, 'description' )
			),
			makeTabStep(
				'analytics',
				fwSiPhaseBStepLine( 7, 'title' ),
				fwSiPhaseBStepLine( 7, 'description' )
			),
			makeTabStep(
				'lock-system-settings',
				fwSiPhaseBStepLine( 8, 'title' ),
				fwSiPhaseBStepLine( 8, 'description' )
			),
			{
				element: '#crawl-drawer [data-action="toggle-crawl-ajax"]',
				popover: {
					title: fwSiPhaseBStepLine( 9, 'title' ),
					description: fwSiPhaseBStepLine( 9, 'description' ),
					side: 'top',
					align: 'center'
				}
			},
			{
				element: '#reindex-drawer .fw-si-reindex',
				popover: {
					title: fwSiPhaseBStepLine( 10, 'title' ),
					description: fwSiPhaseBStepLine( 10, 'description' ),
					side: 'top',
					align: 'center'
				}
			}
		];

		var validSteps = [];
		for ( var i = 0; i < steps.length; i++ ) {
			var st = steps[i];
			var include = false;
			if ( st.activateSubtab ) {
				include = !!document.querySelector( '.fw-si-subtab-panel[data-subtab="' + st.activateSubtab + '"]' );
			} else if ( typeof st.element === 'string' ) {
				include = !!document.querySelector( st.element );
			}
			if ( include ) {
				validSteps.push( st );
			}
		}

		if ( validSteps.length === 0 ) {
			return;
		}

		var d = driverFn( {
			/* false: Driver xe() runs onHighlightStarted before S(activeElement); animation also delays ee/ne vs stage. */
			animate: false,
			smoothScroll: false,
			overlayOpacity: 0.55,
			stagePadding: 12,
			stageRadius: 8,
			allowClose: true,
			disableActiveInteraction: false,
			popoverClass: 'fw-si-wizard-popover',
			showProgress: true,
			steps: validSteps,
			nextBtnText: i18nB.nextBtn || '',
			prevBtnText: i18nB.prevBtn || '',
			doneBtnText: i18nB.doneBtn || '',
			onCloseClick: function () {
				askLeaveSetup(
					function () {
						d.destroy();
					},
					function () {
						saveState( { dismissed: true }, function () {
							d.destroy();
						} );
					}
				);
			},
			onHighlightStarted: function ( el, step, opts ) {
				var idx = d.getActiveIndex();
				if ( fwSiSettingsAreLocked() && idx > 0 && typeof d.moveTo === 'function' ) {
					saveState( { phase: 'b', step: 0 } );
					d.moveTo( 0 );
					return;
				}
				var stepDef = validSteps[idx];
				if ( !stepDef || !stepDef.activateSubtab ) {
					fwSiTabLayoutPollSerial++;
					fwSiTabTourDeferGen++;
					document.body.classList.remove( 'fw-si-wizard-tab-driver-step' );
				}
				/* Tighter spotlight on main settings tabs (Driver stagePadding is uniform inset). */
				if ( stepDef && stepDef.activateSubtab ) {
					document.body.classList.add( 'fw-si-wizard-tab-driver-step' );
					fwSiMergeDriverConfig( d, { stagePadding: 5, stageRadius: 5 } );
				} else {
					fwSiMergeDriverConfig( d, { stagePadding: 12, stageRadius: 8 } );
				}
				if ( stepDef && stepDef.activateSubtab ) {
					/* onHighlightStarted runs before Driver S(__activeElement) + ee/ne. Wait two frames so popover + arrow use the new tab, not the previous one. */
					var subtabForTour = stepDef.activateSubtab;
					var deferId = ++fwSiTabTourDeferGen;
					window.requestAnimationFrame( function () {
						window.requestAnimationFrame( function () {
							if ( deferId !== fwSiTabTourDeferGen ) {
								return;
							}
							switchTab( subtabForTour );
							var tabEl = document.querySelector( '#lock-drawer-tabs > a.nav-tab[data-subtab="' + subtabForTour + '"]' );
							if ( tabEl ) {
								tabEl.scrollIntoView( { behavior: 'auto', block: 'nearest', inline: 'nearest' } );
							}
							if ( typeof d.refresh === 'function' ) {
								d.refresh();
							}
							fwSiPollTabLayoutAndRefresh( d, subtabForTour, 1400 );
						} );
					} );
				} else if ( stepDef && typeof stepDef.element === 'string' ) {
					var target = document.querySelector( stepDef.element );
					if ( target ) {
						target.scrollIntoView( { behavior: 'smooth', block: 'center' } );
					}
				}
				saveState( { phase: 'b', step: idx } );
				if ( idx === 0 && fwSiSettingsAreLocked() && i18nB.unlockBtn ) {
					window.requestAnimationFrame( function () {
						var nextBtn = document.querySelector( '.driver-popover-next-btn' );
						if ( nextBtn ) {
							nextBtn.textContent = i18nB.unlockBtn;
						}
					} );
				}
			},
			onDestroyStarted: function () {
				fwSiActivePhaseBDriver = null;
				fwSiTabLayoutPollSerial++;
				fwSiTabTourDeferGen++;
				document.body.classList.remove( 'fw-si-wizard-tab-driver-step' );
				fwSiDetachPhaseBScrollRefresh();
				removeLegacyWizardAnchor();
				if ( !fwSiPhaseBSkipDestroyPersist ) {
					if ( !d.hasNextStep() ) {
						saveState( { phase: 'b', step: validSteps.length, completed: true } );
					} else {
						saveState( { phase: 'b', step: d.getActiveIndex() } );
					}
				}
				d.destroy();
			}
		} );

		fwSiActivePhaseBDriver = d;

		fwSiAttachPhaseBScrollRefresh( d );

		var startStep = ( state.phase === 'b' && typeof state.step === 'number' && state.step > 0 && state.step < validSteps.length )
			? state.step
			: 0;
		if ( fwSiSettingsAreLocked() && startStep > 0 ) {
			startStep = 0;
			saveState( { phase: 'b', step: 0 } );
		}

		if ( validSteps[ startStep ] && validSteps[ startStep ].activateSubtab ) {
			switchTab( validSteps[ startStep ].activateSubtab );
		}

		d.drive( startStep );

		watchForUnlock( d );
	}

	/**
	 * Auto-advance from the Unlock step when the user clicks Unlock.
	 * Watches .fw-si-lock-bar for the is-locked → is-unlocked class swap.
	 */
	function watchForUnlock( driverInstance ) {
		var lockBar = document.querySelector( '.fw-si-lock-bar' );
		if ( !lockBar ) {
			return;
		}

		var observer = new MutationObserver( function () {
			if ( lockBar.classList.contains( 'is-unlocked' ) && driverInstance.getActiveIndex() === 0 ) {
				observer.disconnect();
				setTimeout( function () {
					driverInstance.moveNext();
				}, 600 );
			}
		} );

		observer.observe( lockBar, { attributes: true, attributeFilter: [ 'class' ] } );
	}

	/* ==========================================================
	   BOOT
	========================================================== */

	function boot() {
		if ( state.completed || state.dismissed ) {
			return;
		}

		var phase = state.phase || 'a';
		var step  = state.step  || 0;

		/* Licensed view after redirect: phase may still be "a" if the user never opened the
		 * Phase A Driver highlight (e.g. dismissed welcome and used Activate directly), so
		 * hookActivateSuccess never ran. Advance to Phase B and start the settings tour. */
		if ( cfg.isActivated ) {
			if ( phase === 'b' ) {
				startPhaseB();
				return;
			}
			saveState(
				{ phase: 'b', step: 0 },
				function ( res ) {
					if ( res && res.success && res.data && res.data.state ) {
						state = res.data.state;
					}
					startPhaseB();
				}
			);
			return;
		}

		if ( phase !== 'a' ) {
			return;
		}

		switch ( step ) {
			case 0:
				showWelcomeModal();
				break;
			case 1:
				highlightRegisterForm();
				break;
			case 2:
			case 3:
				highlightLicenseKey();
				break;
			default:
				showWelcomeModal();
				break;
		}
	}

	/**
	 * Re-run the settings tour (Phase B) from step 1; works after the wizard was completed.
	 */
	function restartPhaseBSettingsTour() {
		if ( !cfg.isActivated ) {
			return;
		}
		saveState(
			{ phase: 'b', step: 0, completed: false, dismissed: false },
			function ( res ) {
				if ( !res || !res.success ) {
					return;
				}
				startPhaseB();
			}
		);
	}

	window.fwSiRestartPhaseBSettingsTour = restartPhaseBSettingsTour;

	function bindFaqWalkthroughLink() {
		var link = document.getElementById( 'fw-si-restart-settings-tour' );
		if ( !link ) {
			return;
		}
		link.addEventListener( 'click', function ( ev ) {
			ev.preventDefault();
			restartPhaseBSettingsTour();
		} );
	}

	function initWizard() {
		boot();
		bindFaqWalkthroughLink();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initWizard );
	} else {
		initWizard();
	}

})();
