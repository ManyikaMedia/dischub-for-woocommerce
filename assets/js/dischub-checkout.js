/**
 * DiscHub Checkout Processing Feedback
 * Shows an inline spinner and method-specific label on #place_order during DiscHub API initialization.
 * Uses WooCommerce's native event-driven lifecycle hooks.
 */

( function() {
	document.addEventListener( 'DOMContentLoaded', function() {
		const config = window.dischubCheckoutConfig || {};
		const i18n = Object.assign(
			{
				sendingEcocash: 'Sending EcoCash Prompt...',
				sendingInnbucks: 'Generating InnBucks Code...',
				processingGeneric: 'Initiating DiscHub Payment...',
			},
			config.i18n || {}
		);

		let savedButtonState = null;
		let isSubmitting = false;
		let abortCheckTimer = null;

		function isDischubSelected( root ) {
			const scope = root || document;
			const selected = scope.querySelector( 'input[name="payment_method"]:checked, input[type="hidden"][name="payment_method"]' );
			return Boolean( selected && 'dischub' === selected.value );
		}

		function getProcessingLabel( root ) {
			const scope = root || document;
			const methodInput = scope.querySelector( 'input[name="dischub_selected_method"]:checked' );
			const method = methodInput ? String( methodInput.value ).toLowerCase() : '';

			if ( 'ecocash' === method ) {
				return i18n.sendingEcocash;
			}
			if ( 'innbucks' === method ) {
				return i18n.sendingInnbucks;
			}
			return i18n.processingGeneric;
		}

		function getPlaceOrderButton( form ) {
			if ( form ) {
				const scoped = form.querySelector( '#place_order' );
				if ( scoped ) {
					return scoped;
				}
			}
			return document.getElementById( 'place_order' );
		}

		function setButtonProcessing( form, deferDisable ) {
			const btn = getPlaceOrderButton( form );
			if ( ! btn ) {
				return;
			}

			if ( savedButtonState && savedButtonState.btn === btn ) {
				return;
			}

			const label = getProcessingLabel( form || document );
			const isInput = 'INPUT' === btn.tagName;

			if ( isInput ) {
				const spinner = document.createElement( 'span' );
				spinner.className = 'dischub-btn-spinner dischub-input-spinner';
				spinner.setAttribute( 'aria-hidden', 'true' );

				savedButtonState = {
					btn: btn,
					isInput: true,
					originalValue: btn.value,
					originalDisabled: btn.disabled,
					injectedSpinner: spinner,
				};

				btn.value = label;
				if ( btn.parentNode ) {
					btn.parentNode.insertBefore( spinner, btn.nextSibling );
				}
			} else {
				const originalNodes = Array.from( btn.childNodes ).map( function( node ) {
					return node.cloneNode( true );
				} );

				const spinner = document.createElement( 'span' );
				spinner.className = 'dischub-btn-spinner';
				spinner.setAttribute( 'aria-hidden', 'true' );

				const labelSpan = document.createElement( 'span' );
				labelSpan.className = 'dischub-btn-label';
				labelSpan.textContent = label;

				savedButtonState = {
					btn: btn,
					isInput: false,
					originalNodes: originalNodes,
					originalDisabled: btn.disabled,
				};

				btn.replaceChildren( spinner, labelSpan );
			}

			btn.classList.add( 'dischub-btn-processing' );
			btn.setAttribute( 'aria-busy', 'true' );
			if ( form && ! form.classList.contains( 'dischub-checkout-processing' ) ) {
				form.classList.add( 'dischub-checkout-processing' );
			}

			if ( deferDisable ) {
				setTimeout( function() {
					if ( savedButtonState && savedButtonState.btn === btn ) {
						btn.disabled = true;
					}
				}, 0 );
			} else {
				btn.disabled = true;
			}
		}

		function restoreButton( form ) {
			isSubmitting = false;

			if ( abortCheckTimer ) {
				clearTimeout( abortCheckTimer );
				abortCheckTimer = null;
			}

			if ( form && form.classList.contains( 'dischub-checkout-processing' ) ) {
				form.classList.remove( 'dischub-checkout-processing' );
			}

			if ( ! savedButtonState ) {
				return;
			}

			const state = savedButtonState;
			savedButtonState = null;
			const btn = state.btn;

			if ( ! btn || ! document.contains( btn ) ) {
				if ( state.injectedSpinner && state.injectedSpinner.parentNode ) {
					state.injectedSpinner.parentNode.removeChild( state.injectedSpinner );
				}
				return;
			}

			btn.classList.remove( 'dischub-btn-processing' );
			btn.removeAttribute( 'aria-busy' );
			btn.disabled = Boolean( state.originalDisabled );

			if ( state.isInput ) {
				btn.value = state.originalValue;
				if ( state.injectedSpinner && state.injectedSpinner.parentNode ) {
					state.injectedSpinner.parentNode.removeChild( state.injectedSpinner );
				}
			} else if ( Array.isArray( state.originalNodes ) ) {
				btn.replaceChildren.apply( btn, state.originalNodes );
			}
		}

		const checkoutForm = document.querySelector( 'form.checkout' );
		const orderReviewForm = document.querySelector( 'form#order_review' );
		const activeForm = checkoutForm || orderReviewForm || null;

		if ( checkoutForm && window.jQuery ) {
			window.jQuery( checkoutForm ).on( 'checkout_place_order_dischub', function() {
				if ( ! isDischubSelected( checkoutForm ) ) {
					return true;
				}

				setButtonProcessing( checkoutForm, false );

				if ( abortCheckTimer ) {
					clearTimeout( abortCheckTimer );
				}
				abortCheckTimer = setTimeout( function() {
					abortCheckTimer = null;
					if ( ! checkoutForm.classList.contains( 'processing' ) ) {
						restoreButton( checkoutForm );
					}
				}, 100 );

				return true;
			} );

			window.jQuery( document.body ).on( 'checkout_error updated_checkout', function() {
				restoreButton( checkoutForm );
			} );
		}

		if ( orderReviewForm && orderReviewForm !== checkoutForm ) {
			orderReviewForm.addEventListener( 'submit', function( event ) {
				if ( ! isDischubSelected( orderReviewForm ) ) {
					return;
				}

				if ( isSubmitting ) {
					event.preventDefault();
					return;
				}

				if (
					! orderReviewForm.noValidate &&
					typeof orderReviewForm.checkValidity === 'function' &&
					! orderReviewForm.checkValidity()
				) {
					return;
				}

				isSubmitting = true;
				setButtonProcessing( orderReviewForm, true );
			} );
		}

		window.addEventListener( 'pageshow', function( event ) {
			if ( event.persisted ) {
				restoreButton( activeForm );
			}
		} );
	} );
} )();
