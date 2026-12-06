/**
 * DiscHub On-Site Polling & Verification Script
 * Features visual countdown and automatic real-time status verification for EcoCash & InnBucks.
 */

( function() {
	document.addEventListener( 'DOMContentLoaded', function() {
		const widget = document.getElementById( 'dischub-onsite-widget' );
		if ( ! widget ) {
			return;
		}

		const config = window.dischubOnsiteConfig || {};
		const i18n = Object.assign(
			{
				checkingIn: 'Checking for payment confirmation in:',
				verifying: 'Verifying payment with DiscHub...',
				verifyingBtn: 'Verifying with DiscHub...',
				manualCheckBtn: "I've Approved on My Phone - Check Status Now",
				confirmed: 'Payment Confirmed! Redirecting to your order confirmation...',
				onHold: 'Payment received and placed on hold for verification. Redirecting...',
				failed: 'Payment Failed or Timed Out. Please try again.',
				failedWithReason: 'Payment Failed: %s',
				retryBtn: 'Try Paying Again',
				waitingNextCheck: 'Waiting for mobile approval. Next check in:',
				retryingIn: 'Retrying in:',
				stillWaiting: 'Still waiting for approval. Please click the button below to verify.',
				networkError: 'Connection error while checking status. Retrying in:',
			},
			config.i18n || {}
		);

		const orderId = config.orderId || widget.dataset.orderId;
		const orderKey = config.orderKey || widget.dataset.orderKey;
		const nonce = config.nonce || widget.dataset.nonce;
		const ajaxUrl = config.ajaxUrl || widget.dataset.ajaxUrl;
		const returnUrl = config.returnUrl || widget.dataset.returnUrl || '';
		const payUrl = config.payUrl || widget.dataset.payUrl || config.retryUrl || widget.dataset.retryUrl || '';

		const statusLabel = document.getElementById( 'dischub-status-label' );
		const countdownSec = document.getElementById( 'dischub-countdown-sec' );
		const progressFill = document.getElementById( 'dischub-progress-fill' );
		const spinner = document.getElementById( 'dischub-spinner-icon' );
		const checkBtn = document.getElementById( 'dischub-manual-check-btn' );
		const checkWrap = document.getElementById( 'dischub-manual-check-wrap' );
		const retryWrap = document.getElementById( 'dischub-retry-wrap' );
		const retryBtn = document.getElementById( 'dischub-retry-btn' );

		let isChecking = false;
		let isFinalized = false;
		let totalSeconds = 15;
		let remainingSeconds = 15;
		let timerInterval = null;
		let attempts = 0;
		const maxChecks = 60;

		function setStatusText( text, stateClass ) {
			if ( ! statusLabel ) {
				return;
			}
			statusLabel.classList.remove( 'dischub-status-confirmed', 'dischub-status-failed', 'dischub-status-on-hold' );
			if ( stateClass ) {
				statusLabel.classList.add( stateClass );
			}
			statusLabel.textContent = text;
		}

		function finalizeUI() {
			isFinalized = true;
			if ( timerInterval ) {
				clearInterval( timerInterval );
			}
			if ( spinner ) {
				spinner.hidden = true;
			}
			if ( countdownSec ) {
				countdownSec.textContent = '';
				countdownSec.style.display = 'none';
			}
			if ( checkWrap ) {
				checkWrap.hidden = true;
			} else if ( checkBtn ) {
				checkBtn.hidden = true;
			}
		}

		function updateTimerUI() {
			if ( countdownSec ) {
				countdownSec.style.display = 'inline';
				countdownSec.textContent = remainingSeconds + 's';
			}
			if ( progressFill && totalSeconds > 0 ) {
				const pct = ( ( totalSeconds - remainingSeconds ) / totalSeconds ) * 100;
				progressFill.style.width = Math.min( Math.max( pct, 0 ), 100 ) + '%';
			}
		}

		function startCountdown( seconds ) {
			if ( isFinalized ) {
				return;
			}
			if ( timerInterval ) {
				clearInterval( timerInterval );
			}
			totalSeconds = seconds;
			remainingSeconds = seconds;
			updateTimerUI();

			timerInterval = setInterval( function() {
				remainingSeconds--;
				updateTimerUI();

				if ( remainingSeconds <= 0 ) {
					clearInterval( timerInterval );
					checkStatus();
				}
			}, 1000 );
		}

		function checkStatus() {
			if ( isChecking || isFinalized ) {
				return;
			}
			isChecking = true;
			attempts++;

			if ( timerInterval ) {
				clearInterval( timerInterval );
			}

			setStatusText( i18n.verifying );
			if ( countdownSec ) {
				countdownSec.textContent = '';
				countdownSec.style.display = 'none';
			}
			if ( checkBtn ) {
				checkBtn.textContent = i18n.verifyingBtn;
				checkBtn.disabled = true;
			}

			const formData = new FormData();
			formData.append( 'action', 'dischub_poll_order_status' );
			formData.append( 'order_id', orderId );
			formData.append( 'order_key', orderKey );
			if ( nonce ) {
				formData.append( 'nonce', nonce );
			}

			fetch( ajaxUrl, {
				method: 'POST',
				body: formData,
			} )
				.then( async ( response ) => {
					const contentType = response.headers.get( 'content-type' ) || '';
					let parsed = null;
					if ( contentType.includes( 'application/json' ) ) {
						parsed = await response.json();
					}
					if ( ! response.ok && ! parsed ) {
						throw new Error( 'HTTP ' + response.status );
					}
					return { httpStatus: response.status, payload: parsed };
				} )
				.then( ( { httpStatus, payload: res } ) => {
					isChecking = false;
					if ( checkBtn ) {
						checkBtn.disabled = false;
						checkBtn.textContent = i18n.manualCheckBtn;
					}

					if ( 401 === httpStatus || 403 === httpStatus ) {
						finalizeUI();
						const authError = ( res && res.data && res.data.error ) ? String( res.data.error ) : i18n.failed;
						setStatusText( authError, 'dischub-status-failed' );
						if ( progressFill ) {
							progressFill.classList.add( 'is-failed' );
							progressFill.style.width = '100%';
						}
						return;
					}

					if ( res && res.success && res.data ) {
						const st = res.data.status;
						const orderSt = res.data.order_status;
						const isSuccess = ( 'success' === st || 'processing' === orderSt || 'completed' === orderSt );
						const isOnHold = ( 'on-hold' === st || 'on-hold' === orderSt );
						const isFailed = ( 'failed' === st || 'failed' === orderSt || 'cancelled' === orderSt );

						if ( isSuccess ) {
							finalizeUI();
							setStatusText( i18n.confirmed, 'dischub-status-confirmed' );
							if ( progressFill ) {
								progressFill.classList.add( 'is-confirmed' );
								progressFill.style.width = '100%';
							}
							setTimeout( function() {
								if ( returnUrl ) {
									window.location.replace( returnUrl );
								} else {
									window.location.reload();
								}
							}, 800 );
							return;
						}

						if ( isOnHold ) {
							finalizeUI();
							setStatusText( i18n.onHold, 'dischub-status-on-hold' );
							if ( progressFill ) {
								progressFill.style.width = '100%';
							}
							setTimeout( function() {
								if ( returnUrl ) {
									window.location.replace( returnUrl );
								} else {
									window.location.reload();
								}
							}, 1200 );
							return;
						}

						if ( isFailed ) {
							finalizeUI();
							const reason = res.data.reason ? String( res.data.reason ).trim() : '';
							const failedMsg = reason
								? i18n.failedWithReason.replace( '%s', reason )
								: i18n.failed;
							setStatusText( failedMsg, 'dischub-status-failed' );
							if ( progressFill ) {
								progressFill.classList.add( 'is-failed' );
								progressFill.style.width = '100%';
							}
							if ( retryBtn ) {
								if ( payUrl ) {
									retryBtn.href = payUrl;
								}
								retryBtn.textContent = i18n.retryBtn;
							}
							if ( retryWrap ) {
								retryWrap.hidden = false;
							}
							return;
						}
					}

					if ( res && ! res.success && res.data && res.data.error ) {
						setStatusText( res.data.error + ' ' + i18n.retryingIn );
					} else {
						setStatusText( i18n.waitingNextCheck );
					}

					if ( attempts < maxChecks ) {
						startCountdown( 8 );
					} else {
						setStatusText( i18n.stillWaiting );
					}
				} )
				.catch( () => {
					isChecking = false;
					if ( checkBtn ) {
						checkBtn.disabled = false;
						checkBtn.textContent = i18n.manualCheckBtn;
					}
					if ( attempts < maxChecks ) {
						setStatusText( i18n.networkError );
						startCountdown( 8 );
					} else {
						setStatusText( i18n.stillWaiting );
					}
				} );
		}

		// Initial countdown (15 seconds).
		setStatusText( i18n.checkingIn );
		startCountdown( 15 );

		// Manual check button.
		if ( checkBtn ) {
			checkBtn.addEventListener( 'click', function( e ) {
				e.preventDefault();
				if ( isChecking || isFinalized ) {
					return;
				}
				if ( timerInterval ) {
					clearInterval( timerInterval );
				}
				checkStatus();
			} );
		}
	} );
} )();
