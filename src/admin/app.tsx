import * as React from "react";
import { useCallback, useEffect, useRef, useState } from "@wordpress/element";

import { Alert, AlertTitle } from "@morawp/ui/alert";
import { Button } from "@morawp/ui/button";
import { ConnectView } from "./connect-view";
import { useSetupLinkIntake } from "./setup-link";
import { ApprovalWindow, ConnectionMark } from "./scenes";
import { ActionRow, siteAddress, StateCard, TONE, Working } from "./stage";
import { Loader2Icon, PlugIcon } from "@morawp/ui/icons";
import {
	ConnectedView,
	useWebsiteMenu,
	websiteMenuAvailable,
} from "./connected-view";
import { PageHeader } from "./page-frame";
import { PageNotices, PageToaster } from "./notices";
import { ajaxPost } from "./ajax";
import { fetchPendingState, useConnectionStatus } from "./status-hooks";
import type { Bootstrap, ConnectionOffer, ConnectionResolution } from "./types";

// Gateway's callback may land a little after the approval; read until it does.
const OFFER_CHECK_MS = 5_000;
// How long to follow a confirmation whose reply was lost.
const FOLLOW_LIMIT_MS = 3 * 60 * 1000;

function hasRunOut( offer: ConnectionOffer ) {
	return (
		! offer.confirmationStarted &&
		!! offer.expiresAt &&
		Date.parse( offer.expiresAt ) <= Date.now()
	);
}

/**
 * The last step of connecting: the key Gateway staged only works once an
 * administrator confirms it here, so the website owner finishes the connection.
 */
function ConnectionApproval( {
	bootstrap,
	children,
}: {
	bootstrap: Bootstrap;
	children: React.ReactNode;
} ) {
	const [ resolution, setResolution ] =
		useState< ConnectionResolution | null >(
			bootstrap.connectionResolution,
		);
	const [ error, setError ] = useState( "" );
	const [ busy, setBusy ] = useState( false );
	// After a reply was lost, follow the submitted attempt until WordPress
	// activates it or ends it; an interim answer is not its outcome.
	const [ submitted, setSubmitted ] = useState< {
		attemptId: string;
		at: number;
	} | null >( null );
	const submitting = useRef( false );
	const shown = useRef( resolution );
	shown.current = resolution;
	const watching =
		!! submitted || ( !! bootstrap.pendingConnection && ! resolution );

	useEffect( () => {
		if ( ! watching ) {
			return undefined;
		}
		let cancelled = false;
		const check = async () => {
			if ( submitted && Date.now() - submitted.at > FOLLOW_LIMIT_MS ) {
				setSubmitted( null );
				return;
			}
			if ( "visible" !== document.visibilityState ) {
				return;
			}
			const result = await fetchPendingState( bootstrap );
			if ( cancelled || ! result ) {
				return;
			}
			// The attempt this tab showed or submitted is now the live connection,
			// whatever else is pending since.
			const attempt =
				submitted?.attemptId || shown.current?.activate?.attemptId;
			const finished =
				( !! attempt && attempt === result.activeAttemptId ) ||
				( "connected" === result.state && ! bootstrap.connected );
			const reconnectArrived =
				!! result.identityReconnectPending &&
				! bootstrap.identityReconnectNonce;
			if ( finished || reconnectArrived ) {
				window.location.reload();
				return;
			}
			setResolution( result.resolution ?? null );
			if ( "none" === result.state || "expired" === result.state ) {
				setSubmitted( null );
			}
		};
		const timer = window.setInterval( () => void check(), OFFER_CHECK_MS );
		document.addEventListener( "visibilitychange", check );
		void check();
		return () => {
			cancelled = true;
			window.clearInterval( timer );
			document.removeEventListener( "visibilitychange", check );
		};
	}, [ bootstrap, watching, submitted ] );

	const resolve = useCallback(
		async (
			choice: keyof ConnectionResolution,
			nonce: string,
			attemptId = "",
		) => {
			if ( submitting.current ) {
				return;
			}
			submitting.current = true;
			setBusy( true );
			setError( "" );
			try {
				const { payload } = await ajaxPost(
					"morawp_resolve_connection",
					bootstrap.actions.pendingStatusNonce,
					{ choice, approval_nonce: nonce },
					{
						url: bootstrap.actions.ajaxUrl,
						nonceField: "_wpnonce",
						timeoutMs: 20_000,
						parseHttpErrors: true,
					},
				);
				if ( payload?.success ) {
					window.location.reload();
					return;
				}
				setError(
					payload?.data?.message ??
						bootstrap.copy.connectionResolutionError,
				);
			} catch {
				setError( bootstrap.copy.connectionResolutionError );
			}
			// The confirmation may have started even though its reply was lost.
			setSubmitted( { attemptId, at: Date.now() } );
			submitting.current = false;
			setBusy( false );
		},
		[ bootstrap ],
	);

	const choice = resolution?.activate ? "activate" : "restore";
	const offer = resolution?.[ choice ];
	const deadline =
		"activate" === choice && offer && ! offer.confirmationStarted
			? Date.parse( offer.expiresAt ?? "" )
			: NaN;
	const [ , setExpired ] = useState( 0 );
	// Re-render at the deadline so a card left open does not stay actionable.
	useEffect( () => {
		if ( Number.isNaN( deadline ) ) {
			return undefined;
		}
		const timer = window.setTimeout(
			() => setExpired( deadline ),
			Math.max( 0, deadline - Date.now() ) + 250,
		);
		return () => window.clearTimeout( timer );
	}, [ deadline ] );
	// A run-out approval is the regular screen's "expired" moment, not this card.
	if ( ! offer || ( "activate" === choice && hasRunOut( offer ) ) ) {
		return <>{ children }</>;
	}
	const { copy } = bootstrap;
	const activating = "activate" === choice;
	const retrying = activating && !! offer.confirmationStarted;
	let body = copy.restoreConnectionDescription;
	if ( activating ) {
		body = retrying
			? copy.confirmConnectionRetryDescription
			: copy.confirmConnectionDescription;
	}
	return (
		<StateCard
			body={ body }
			mark={
				<ConnectionMark
					badge={ {
						icon: PlugIcon,
						tone: retrying ? TONE.attention : TONE.progress,
					} }
				/>
			}
			side={ {
				kind: "picture",
				node: (
					<ApprovalWindow
						address={ siteAddress( bootstrap ) }
						copy={ bootstrap.copy }
						state="finishing"
					/>
				),
			} }
			title={
				activating
					? copy.confirmConnectionTitle
					: copy.restoreConnectionTitle
			}
		>
			<div className="flex flex-col items-start gap-4">
				{ offer.workspace ? (
					<p className="inline-flex items-center gap-2 rounded-full border border-border px-3 py-1 text-[length:var(--text-sm)] text-foreground">
						<span className="text-muted-foreground">
							{ copy.workspaceLabel }
						</span>
						<span className="font-medium">{ offer.workspace }</span>
					</p>
				) : null }
				<ActionRow>
					<Button
						disabled={ busy }
						onClick={ () =>
							void resolve( choice, offer.nonce, offer.attemptId )
						}
						type="button"
					>
						{ busy ? (
							<Loader2Icon
								aria-hidden="true"
								className="animate-spin motion-reduce:animate-none"
								data-icon="inline-start"
							/>
						) : null }
						{ activating
							? copy.confirmConnection
							: copy.restoreConnection }
					</Button>
				</ActionRow>
				{ error ? (
					<p
						className="text-[length:var(--text-sm)] text-destructive"
						role="alert"
					>
						{ error }
					</p>
				) : null }
			</div>
		</StateCard>
	);
}

function App( { bootstrap: initialBootstrap }: { bootstrap: Bootstrap } ) {
	const bootstrap = useConnectionStatus( initialBootstrap );
	const intake = useSetupLinkIntake( initialBootstrap );
	// A setup link's credentials can be saved before MoraWP confirms them;
	// until then the page shows the setup finishing, not a connected site.
	const connected =
		!! bootstrap.identityReconnectNonce ||
		( bootstrap.connected && ! bootstrap.pendingConnection?.setupMode );
	const websiteMenu = useWebsiteMenu( bootstrap );
	const websiteRows =
		connected &&
		"busy" !== intake.state &&
		websiteMenuAvailable( bootstrap );
	return (
		<div className="morawp-app text-foreground">
			{ /* wp-admin's #wpbody is already the page's main landmark. */ }
			<div className="morawp-page flex flex-col bg-[var(--page)]">
				<PageHeader
					bootstrap={ bootstrap }
					connected={ connected && "busy" !== intake.state }
					websiteItems={ websiteRows ? websiteMenu.items : undefined }
				/>
				{ websiteRows ? websiteMenu.dialogs : null }
				<PageToaster bootstrap={ bootstrap } />
				<div className="mx-auto grid w-full max-w-[1200px] gap-10 px-6 py-10 sm:px-10 sm:py-12">
					<p aria-live="polite" className="sr-only">
						{ bootstrap.status.label }
					</p>
					<PageNotices bootstrap={ bootstrap } />
					{ bootstrap.refreshNotice ? (
						<PageNotices
							key={ bootstrap.refreshNotice.fingerprint }
							bootstrap={ {
								...bootstrap,
								notices: [ bootstrap.refreshNotice ],
							} }
						/>
					) : null }
					{ "failed" === intake.state ? (
						<Alert variant="warning">
							<AlertTitle>{ intake.message }</AlertTitle>
							{ intake.retry ? (
								<Button
									className="mt-2"
									onClick={ intake.retry }
									size="sm"
									variant="outline"
								>
									{ bootstrap.copy.setupLinkTryAgain }
								</Button>
							) : null }
						</Alert>
					) : null }
					{ "consent" === intake.state ? (
						<Alert>
							<AlertTitle>
								{ bootstrap.copy.setupLinkConsentTitle }
							</AlertTitle>
							<p>{ bootstrap.copy.setupLinkConsentBody }</p>
							<Button className="mt-2" onClick={ intake.retry }>
								{ bootstrap.copy.setupLinkContinue }
							</Button>
						</Alert>
					) : null }
					<div className="grid gap-10">
						{ "busy" === intake.state ? (
							<div className="grid justify-items-center py-16">
								<Working
									label={ bootstrap.copy.setupLinkReading }
								/>
							</div>
						) : null }
						{ "busy" !== intake.state &&
						"consent" !== intake.state ? (
							// A staged key waiting for this administrator replaces the
							// regular card until it is confirmed.
							<ConnectionApproval bootstrap={ initialBootstrap }>
								{ connected ? (
									<ConnectedView bootstrap={ bootstrap } />
								) : (
									<ConnectView bootstrap={ bootstrap } />
								) }
							</ConnectionApproval>
						) : null }
					</div>
				</div>
			</div>
		</div>
	);
}

export { App };
