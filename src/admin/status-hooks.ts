import { useEffect, useState } from "@wordpress/element";

import { ajaxPost } from "./ajax";
import type {
	PendingState,
	ConnectionResolution,
	Bootstrap,
	SetupProgress,
	SetupRecovery,
} from "./types";

// Between Gateway syncs the server answers from stored state for a minute, so
// asking a little more often picks up each new check soon after it lands.
const PENDING_REFRESH_INTERVAL_MS = 20000;
const PENDING_REFRESH_LIMIT = 10;
// The first setup ends in seconds, so ask often, for two minutes at most.
const SETUP_REFRESH_INTERVAL_MS = 2000;
const SETUP_REFRESH_LIMIT = 60;
// After about 20 seconds the screen says so and offers Check now.
const SETUP_SLOW_AFTER_ATTEMPTS = 10;
// A dropped request is retried with a growing pause before the screen gives up.
const FAILED_REFRESH_RETRIES = 3;
const FAILED_REFRESH_BACKOFF_MS = 3000;

export function useConnectionStatus( bootstrap: Bootstrap ) {
	const [ connection, setConnection ] = useState( bootstrap );

	useEffect( () => {
		if ( ! bootstrap.connected ) {
			return;
		}
		let controller = new AbortController();
		let pendingTimer = 0;
		let cancelled = false;
		let failures = 0;
		let pendingAttempts = 0;
		const fail = () => {
			if ( cancelled ) {
				return;
			}
			setConnection( ( current ) => ( {
				...current,
				status: {
					label: bootstrap.copy.refreshFailed,
					tone: "warning",
				},
				verificationMessage: bootstrap.copy.refreshFailedDescription,
				// Polling stops here, so a pending check must not keep spinning.
				verificationStalled: true,
			} ) );
		};
		const retryOrFail = ( attempt: number ) => {
			if ( cancelled ) {
				return;
			}
			if ( failures >= FAILED_REFRESH_RETRIES ) {
				fail();
				return;
			}
			failures += 1;
			setConnection( ( current ) => ( {
				...current,
				verificationMessage: bootstrap.copy.setupRetrying,
			} ) );
			pendingTimer = window.setTimeout(
				() => refresh( attempt ),
				FAILED_REFRESH_BACKOFF_MS * failures,
			);
		};
		const refresh = ( attempt: number ) => {
			controller = new AbortController();
			void ajaxPost(
				"morawp_auto_sync_status",
				bootstrap.actions.autoSyncNonce,
				{},
				{
					url: bootstrap.actions.ajaxUrl,
					nonceField: "_wpnonce",
					timeoutMs: 20000,
					controller,
				},
			)
				.then( ( { payload } ) => {
					if ( cancelled ) {
						return;
					}
					const data = payload?.success ? payload.data : null;
					if (
						! data ||
						( data.connectionStateKnown !== false &&
							typeof data.connected !== "boolean" ) ||
						! data.diagnostics ||
						! data.status
					) {
						// The site answered, so this is not a dropped request to retry.
						fail();
						return;
					}
					failures = 0;
					setConnection( ( current ) => ( {
						...current,
						...( data.connectionStateKnown === false
							? {}
							: {
									connected:
										data.connected && ! data.disconnected,
									needsReconnect: data.needsReconnect,
									identityReconnectNonce:
										data.identityReconnectNonce ?? "",
									runtimeSecretUnavailable:
										data.runtimeSecretUnavailable,
									runtimeSecretKeysChanged:
										data.runtimeSecretKeysChanged === true,
									runtimeSecretMessage:
										data.runtimeSecretMessage ?? "",
									canStartConnection: data.canStartConnection,
									blockers: data.blockers,
									agentAccessBlock:
										data.agentAccessBlock ?? "",
									copyDecisionPending:
										data.copyDecisionPending === true,
									lastHeardAt: data.lastHeardAt ?? "",
							  } ),
						diagnostics: data.diagnostics,
						status:
							data.outcome === "failed" ||
							data.connectionStateKnown === false
								? {
										label: bootstrap.copy.refreshFailed,
										tone: "warning",
								  }
								: data.status,
						verificationMessage:
							data.connectionStateKnown === false
								? bootstrap.copy.refreshFailedDescription
								: data.verificationMessage,
						verificationPending: data.verificationPending === true,
						// A slow first setup offers Check now while asking continues.
						verificationStalled:
							"setting_up" === data.setup?.phase &&
							attempt >= SETUP_SLOW_AFTER_ATTEMPTS,
						setupGaveUp: false,
						refreshNotice: data.notice,
						setup: data.setup ?? null,
						setupFailureMessage: data.setupFailureMessage ?? "",
					} ) );
					if ( "setting_up" === data.setup?.phase ) {
						if ( attempt < SETUP_REFRESH_LIMIT ) {
							pendingTimer = window.setTimeout(
								() => refresh( attempt + 1 ),
								SETUP_REFRESH_INTERVAL_MS,
							);
							return;
						}
						// Out of tries: stop the spinner, stop saying it keeps trying, offer Check now.
						setConnection( ( current ) => ( {
							...current,
							verificationStalled: true,
							setupGaveUp: true,
						} ) );
						return;
					}
					// Gateway re-checks the site after this sync. Keep asking until
					// that check lands, so a recovered site stops showing the failure.
					if ( data.verificationPending !== true ) {
						return;
					}
					// Setup refreshes do not use up the follow-up checks.
					pendingAttempts += 1;
					if ( pendingAttempts < PENDING_REFRESH_LIMIT ) {
						pendingTimer = window.setTimeout(
							() => refresh( attempt + 1 ),
							PENDING_REFRESH_INTERVAL_MS,
						);
						return;
					}
					setConnection( ( current ) => ( {
						...current,
						verificationMessage: bootstrap.copy.checkStalled,
						verificationStalled: true,
					} ) );
				} )
				.catch( () => retryOrFail( attempt ) );
		};
		refresh( 1 );
		return () => {
			cancelled = true;
			window.clearTimeout( pendingTimer );
			controller.abort();
		};
	}, [ bootstrap ] );

	return connection;
}

// Gateway allows 20 reads a minute per request, shared with the approval
// page. Polling plus focus checks stay well under that, even with two tabs.
const PENDING_POLL_INTERVAL_MS = 15000;
const PENDING_MIN_GAP_MS = 5000;

function secondsUntil( expiresAt: string | null ) {
	if ( ! expiresAt ) {
		return null;
	}
	return Math.max(
		0,
		Math.round( ( Date.parse( expiresAt ) - Date.now() ) / 1000 ),
	);
}

const RELOADED_FOR = "morawp_reloaded_for_attempt";

// One reload per replaced attempt: if the page still disagrees afterwards,
// staying put is better than reloading in a loop. The history entry keeps
// the mark across that one reload, and a fresh visit starts without it.
function firstReloadFor( attempt: string ) {
	try {
		const state = window.history.state ?? {};
		if ( state[ RELOADED_FOR ] === attempt ) {
			return false;
		}
		window.history.replaceState(
			{ ...state, [ RELOADED_FOR ]: attempt },
			"",
		);
	} catch {
		// Nowhere to remember the reload: stay put rather than loop.
		return false;
	}
	return true;
}

// null when the check could not be read: a missed check only delays the
// update, because the next poll or focus asks again.
export async function fetchPendingState( bootstrap: Bootstrap ): Promise< {
	canReopen?: boolean;
	canRetry?: boolean;
	expiresAt?: string | null;
	setupApprovalPending?: boolean;
	setupRecovery?: SetupRecovery;
	setupMode?: boolean;
	setupFailed?: boolean;
	setupFailureMessage?: string;
	attemptId?: string;
	attemptSeq?: number;
	stale?: boolean;
	resolution?: ConnectionResolution | null;
	activeAttemptId?: string | null;
	identityReconnectPending?: boolean;
	identityReconnectNonce?: string;
	state: PendingState | "connected" | "none" | "awaiting_local";
} | null > {
	try {
		const { payload } = await ajaxPost(
			"morawp_pending_connection_status",
			bootstrap.actions.pendingStatusNonce,
			{},
			{
				url: bootstrap.actions.ajaxUrl,
				nonceField: "_wpnonce",
				timeoutMs: 20000,
			},
		);
		return payload?.success && payload.data?.state ? payload.data : null;
	} catch {
		return null;
	}
}

/**
 * Follow a waiting connection request: ask where it stands every few seconds
 * and whenever the tab regains focus, count down to its expiry, and reload
 * once the callback has connected the website.
 *
 * @param bootstrap The page state, with the waiting request if there is one.
 */
export function usePendingConnection( bootstrap: Bootstrap ) {
	const pending = bootstrap.pendingConnection;
	const [ state, setState ] = useState( (): PendingState | null => {
		if ( ! pending ) {
			return null;
		}
		if ( pending.completing ) {
			return "finishing";
		}
		return pending.held ? "held" : "waiting";
	} );
	const [ secondsLeft, setSecondsLeft ] = useState( () =>
		secondsUntil( pending?.expiresAt ?? null ),
	);
	// A failed handshake restores the request, and with it the approval link.
	const [ canReopen, setCanReopen ] = useState( pending?.canReopen ?? false );
	// A setup link's request: whether MoraWP's side can be asked again.
	const [ setup, setSetup ] = useState(
		(): SetupProgress => ( {
			approvalPending: pending?.setupApprovalPending ?? false,
			canRetry: pending?.canRetry ?? false,
			recovery: pending?.setupRecovery ?? null,
			failureMessage: pending?.setupFailed
				? pending.setupFailureMessage ?? bootstrap.copy.setupLinkError
				: null,
		} ),
	);

	useEffect( () => {
		if ( ! pending ) {
			return;
		}
		let cancelled = false;
		let stopped = false;
		let inFlight = false;
		let lastCheck = 0;
		// Another tab may replace the request; the countdown follows the
		// expiry each answer carries, not the one this page loaded with.
		let expiresAt = pending.expiresAt;
		let finishing = pending.completing;
		let askedAtExpiry = false;
		const check = () => {
			if (
				stopped ||
				inFlight ||
				Date.now() - lastCheck < PENDING_MIN_GAP_MS
			) {
				return;
			}
			inFlight = true;
			lastCheck = Date.now();
			void fetchPendingState( bootstrap )
				.then( ( result ) => {
					if ( cancelled || ! result ) {
						return;
					}
					const next = result.state;
					if ( next === "awaiting_local" ) {
						stop();
						return;
					}
					finishing = next === "finishing";
					if ( next === "expired" || next === "none" ) {
						stop();
					}
					// Another tab replaced the attempt: its controls and nonces
					// belong to the new one, so read the page again.
					// A restart can keep the Gateway request ID under a new local
					// attempt number, which Cancel must name.
					const replaced =
						( ( undefined !== result.attemptId &&
							undefined !== pending.attemptId &&
							result.attemptId !== pending.attemptId ) ||
							( undefined !== result.attemptSeq &&
								undefined !== pending.attemptSeq &&
								result.attemptSeq !== pending.attemptSeq ) ||
							// A failed restart elsewhere left this request
							// uncancellable: the reload offers Start again.
							( !! result.stale && ! pending.stale ) ||
							( undefined !== result.setupMode &&
								Boolean( result.setupMode ) !==
									Boolean( pending.setupMode ) ) ) &&
						firstReloadFor(
							`${ result.attemptId ?? "mode" }:${
								result.attemptSeq ?? ""
							}:${ result.stale ? "stale" : "" }`
						);
					if ( next === "connected" || replaced ) {
						window.location.reload();
					} else if ( next === "none" ) {
						// Another tab cancelled the request: nothing is left to
						// count down, so the clock cannot call it expired.
						expiresAt = null;
						setState( null );
					} else {
						setState( next );
					}
					if ( typeof result.canReopen === "boolean" ) {
						setCanReopen( result.canReopen );
					}
					if ( pending.setupMode ) {
						setSetup( ( current ) => ( {
							approvalPending:
								result.setupApprovalPending ??
								current.approvalPending,
							canRetry: result.canRetry ?? current.canRetry,
							recovery:
								result.setupRecovery === undefined
									? current.recovery
									: result.setupRecovery,
							failureMessage: result.setupFailed
								? result.setupFailureMessage ??
								  bootstrap.copy.setupLinkError
								: current.failureMessage,
						} ) );
						// MoraWP ended it: nothing changes from here.
						if ( result.setupFailed ) {
							stop();
						}
					}
					if (
						result.expiresAt !== undefined &&
						result.expiresAt !== expiresAt
					) {
						expiresAt = result.expiresAt;
						askedAtExpiry = false;
					}
				} )
				.finally( () => {
					inFlight = false;
				} );
		};
		const tick = () => {
			const left = secondsUntil( expiresAt );
			setSecondsLeft( left );
			// The browser clock may run ahead of the server, so a local expiry
			// only asks once more; polling stops when the server says expired.
			if ( left === 0 && ! finishing && ! askedAtExpiry ) {
				askedAtExpiry = true;
				setState( "expired" );
				lastCheck = 0;
				check();
			}
		};
		const poll = window.setInterval( check, PENDING_POLL_INTERVAL_MS );
		const clock = window.setInterval( tick, 1000 );
		const stop = () => {
			stopped = true;
			window.clearInterval( poll );
			window.clearInterval( clock );
			window.removeEventListener( "focus", check );
		};
		window.addEventListener( "focus", check );
		check();
		return () => {
			cancelled = true;
			stop();
		};
	}, [ bootstrap, pending ] );

	return { canReopen, secondsLeft, setup, setSetup, state };
}
