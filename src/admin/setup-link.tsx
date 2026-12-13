import * as React from "react";
import { useEffect, useRef, useState } from "@wordpress/element";
import type { FormEvent, ReactNode } from "react";

import { Button } from "@morawp/ui/button";
import {
	CircleAlertIcon,
	KeyRoundIcon,
	PlugIcon,
	RefreshCwIcon,
	ShieldIcon,
} from "@morawp/ui/icons";
import { ActionForm } from "./action-controls";
import { ajaxPost } from "./ajax";
import {
	AgentLogo,
	agentApp,
	ConnectionMark,
	SetupLinkChat,
	WaitingWindow,
} from "./scenes";
import { ActionRow, StateCard, TONE } from "./stage";
import type {
	Bootstrap,
	SetupLink,
	SetupLinkPreview,
	SetupProgress,
} from "./types";

const SETUP_FRAGMENT = "morawp_setup";
const POLICY_ID = "morawp-setup-link-policy";
const SETUP_TOKEN = /^mws_[A-Za-z0-9_-]{43}$/;
// The login page keeps the token here, since WordPress drops the fragment.
const LOGIN_CARRY_KEY = "morawp_setup_token";

// The fragment is read once per page load, even if the hook mounts again.
let intakeStarted = false;

function currentHash(): string {
	return window.location?.hash ?? "";
}

/** The setup token in this page's fragment, if it carries exactly one. */
function fragmentToken(): string | null {
	const hash = currentHash().replace( /^#/, "" );
	if ( ! hash ) {
		return null;
	}
	const values = new URLSearchParams( hash ).getAll( SETUP_FRAGMENT );
	return 1 === values.length && SETUP_TOKEN.test( values[ 0 ] )
		? values[ 0 ]
		: null;
}

/** A token the login page carried over; kept until intake stores it. */
function carriedToken(): string | null {
	try {
		const token = window.sessionStorage?.getItem( LOGIN_CARRY_KEY ) ?? null;
		return token && SETUP_TOKEN.test( token ) ? token : null;
	} catch {
		return null;
	}
}

function forgetCarriedToken() {
	try {
		window.sessionStorage?.removeItem( LOGIN_CARRY_KEY );
	} catch {
		// Nothing to forget.
	}
}

function dropFragment() {
	const { pathname, search } = window.location;
	window.history.replaceState( window.history.state, "", pathname + search );
}

/**
 * Hands one setup token to WordPress. Returns the warning to show,
 * "already-shown" if the initial page has it, or null after triggering reload.
 *
 * @param bootstrap  The page state with the intake nonce.
 * @param setupToken The token from the link.
 */
async function storeSetupToken(
	bootstrap: Bootstrap,
	setupToken: string,
): Promise< { message: string; retryable: boolean } | "already-shown" | null > {
	try {
		const { ok, payload } = await ajaxPost(
			"morawp_setup_intake",
			bootstrap.actions.setupIntakeNonce,
			{ setupToken, preview_consent: "continue" },
			{
				url: bootstrap.actions.ajaxUrl,
				nonceField: "_wpnonce",
				parseHttpErrors: true,
				timeoutMs: 20000,
			},
		);
		if ( payload?.success ) {
			forgetCarriedToken();
			const setupLink: Bootstrap[ "setupLink" ] = payload.data?.setupLink;
			if ( "invalid" === setupLink?.state ) {
				const initialLink = bootstrap.setupLink;
				if (
					"invalid" === initialLink?.state &&
					initialLink.tokenRef === setupLink.tokenRef
				) {
					return "already-shown";
				}
				// WordPress discarded the link, so reloading would lose the message.
				return {
					message:
						setupLink.message || bootstrap.copy.setupLinkInvalid,
					retryable: false,
				};
			}
			window.location.reload();
			return null;
		}
		// A refused token will not get better; anything else may.
		const refused =
			! ok && "morawp_setup_invalid_token" === payload?.data?.code;
		if ( refused ) {
			forgetCarriedToken();
		}
		return {
			message: payload?.data?.message || bootstrap.copy.setupLinkError,
			retryable: ! refused,
		};
	} catch {
		return { message: bootstrap.copy.setupLinkError, retryable: true };
	}
}

/**
 * A link from an AI app or MoraWP opens this page with the setup token in
 * its fragment, which never reaches a server log. Hand it to PHP once, take
 * it out of the address bar first, then show the intake message or reload
 * for WordPress to render the result.
 *
 * @param bootstrap The page state with the intake nonce.
 */
export function useSetupLinkIntake( bootstrap: Bootstrap ) {
	const [ state, setState ] = useState<
		"idle" | "consent" | "busy" | "failed"
	>( "idle" );
	const [ message, setMessage ] = useState( "" );
	// Kept in memory until WordPress stores it, so a failed try can repeat.
	const [ token, setToken ] = useState< string | null >( null );

	const send = ( setupToken: string ) => {
		setState( "busy" );
		void storeSetupToken( bootstrap, setupToken ).then( ( outcome ) => {
			if ( null === outcome ) {
				return;
			}
			if ( "already-shown" === outcome ) {
				setMessage( "" );
				setToken( null );
				setState( "idle" );
				return;
			}
			setMessage( outcome.message );
			setToken( outcome.retryable ? setupToken : null );
			setState( "failed" );
		} );
	};

	useEffect( () => {
		if ( intakeStarted ) {
			return;
		}
		intakeStarted = true;
		const hasFragment = currentHash().includes( SETUP_FRAGMENT );
		const found = fragmentToken() ?? carriedToken();
		if ( hasFragment ) {
			dropFragment();
		}
		if ( found ) {
			setToken( found );
			setState( "consent" );
		} else if ( hasFragment ) {
			setMessage( bootstrap.copy.setupLinkInvalid );
			setState( "failed" );
		}
		// The fragment is read once per page load.
	}, [ bootstrap ] );

	const retry = token ? () => send( token ) : undefined;
	return { message, retry, state };
}

// A form for one setup link: its tokenRef and the nonce bound to it.
function SetupForm( {
	action,
	bootstrap,
	children,
	describedBy,
	nonce,
	policyVersion,
	tokenRef,
	variant = "default",
}: {
	action: string;
	bootstrap: Bootstrap;
	children: ReactNode;
	describedBy?: string;
	nonce: string;
	/** The policy shown next to Connect; PHP refuses any other version. */
	policyVersion?: string;
	tokenRef: string;
	variant?: "default" | "ghost";
} ) {
	const [ loading, setLoading ] = useState( false );
	return (
		<form
			action={ bootstrap.actions.url }
			method="post"
			onSubmit={ ( event: FormEvent< HTMLFormElement > ) => {
				// One submission per page: Connect starts a request.
				if ( loading ) {
					event.preventDefault();
					return;
				}
				setLoading( true );
			} }
		>
			<input name="action" type="hidden" value={ action } />
			<input name="token_ref" type="hidden" value={ tokenRef } />
			<input name="_wpnonce" type="hidden" value={ nonce } />
			{ policyVersion ? (
				<input
					name="policy_version"
					type="hidden"
					value={ policyVersion }
				/>
			) : null }
			<Button
				aria-describedby={ describedBy }
				loading={ loading }
				type="submit"
				variant={ variant }
			>
				{ children }
			</Button>
		</form>
	);
}

function hostOf( url: string ) {
	return url.replace( /^https?:\/\//, "" ).replace( /\/$/, "" );
}

function Fact( { label, children }: { label: string; children: ReactNode } ) {
	return (
		<div className="flex items-center justify-between gap-4 border-t border-border px-5 py-3.5 first:border-t-0">
			<dt className="text-[length:var(--text-sm)] text-muted-foreground">
				{ label }
			</dt>
			<dd className="m-0 flex min-w-0 items-center gap-2 text-[length:var(--text-sm)] font-medium text-foreground">
				{ children }
			</dd>
		</div>
	);
}

// Who asks, on one card as on MoraWP's approval page: the Workspace and
// the AI app it asked for. The body already names the website.
function SetupFacts( {
	copy,
	preview,
}: {
	copy: Record< string, string >;
	preview: SetupLinkPreview;
} ) {
	return (
		<dl className="m-0 overflow-hidden rounded-[var(--radius-card)] border border-border bg-card shadow-[var(--shadow-card)]">
			<Fact label={ copy.setupLinkWorkspace }>
				<span className="truncate">{ preview.workspaceName }</span>
			</Fact>
			{ preview.agentName ? (
				<Fact label={ copy.setupLinkAgent }>
					<AgentLogo
						app={ agentApp( preview.agentName ) }
						className="size-4"
					/>
					<span className="truncate">{ preview.agentName }</span>
				</Fact>
			) : null }
		</dl>
	);
}

// Which Workspace and AI app ask, and the warning, before Connect.
function SetupPreview( {
	bootstrap,
	link,
	preview,
}: {
	bootstrap: Bootstrap;
	link: SetupLink;
	preview: SetupLinkPreview;
} ) {
	const { copy } = bootstrap;
	const host = hostOf( preview.requestedUrl );
	return (
		<StateCard
			body={ copy.setupLinkBody.replace( "%s", host ) }
			mark={ <ConnectionMark /> }
			side={ {
				kind: "picture",
				node: preview.agentName ? (
					<SetupLinkChat
						address={ host }
						appName={ preview.agentName }
						copy={ copy }
					/>
				) : (
					<WaitingWindow address={ host } copy={ copy } />
				),
			} }
			title={ copy.setupLinkTitle }
		>
			<div className="grid max-w-[480px] gap-6">
				<SetupFacts copy={ copy } preview={ preview } />
				<div className="flex gap-3 text-start">
					<ShieldIcon
						aria-hidden="true"
						className="mt-0.5 size-4 shrink-0 text-[var(--warning)]"
					/>
					<p className="m-0 text-[length:var(--text-sm)] leading-relaxed text-muted-foreground">
						<span className="font-medium text-foreground">
							{ copy.setupLinkWarning }
						</span>{ " " }
						{ copy.setupLinkWarningDetail }
					</p>
				</div>
				<ActionRow>
					<SetupForm
						action="morawp_setup_connect"
						bootstrap={ bootstrap }
						describedBy={ link.policy ? POLICY_ID : undefined }
						nonce={ link.nonces.connect }
						policyVersion={ link.policy?.version }
						tokenRef={ link.tokenRef }
					>
						<PlugIcon aria-hidden="true" data-icon="inline-start" />
						{ copy.setupLinkConnect }
					</SetupForm>
					<SetupForm
						action="morawp_setup_decline"
						bootstrap={ bootstrap }
						nonce={ link.nonces.decline }
						tokenRef={ link.tokenRef }
						variant="ghost"
					>
						{ copy.setupLinkDecline }
					</SetupForm>
				</ActionRow>
				{ link.policy ? (
					// What Connect agrees to, one quiet line like the Dashboard's
					// approval card.
					<p
						className="m-0 text-[length:var(--text-sm)] text-muted-foreground"
						id={ POLICY_ID }
					>
						<KeyRoundIcon
							aria-hidden="true"
							className="me-1.5 inline size-3.5 align-[-2px]"
						/>
						{ link.policy.text }
					</p>
				) : null }
			</div>
		</StateCard>
	);
}

// A link that cannot be used here: why, and the way on.
function SetupProblem( {
	bootstrap,
	link,
}: {
	bootstrap: Bootstrap;
	link: SetupLink;
} ) {
	const { copy } = bootstrap;
	// Dismiss only forgets the link here: nobody decided, so MoraWP isn't told.
	const canDismiss = "" !== link.tokenRef && "" !== link.nonces.dismiss;
	return (
		<StateCard
			body={ link.message || copy.setupLinkError }
			mark={
				<ConnectionMark
					badge={ { icon: CircleAlertIcon, tone: TONE.attention } }
				/>
			}
			title={ copy.setupLinkProblemTitle }
		>
			<ActionRow>
				{ "error" === link.state ? (
					<Button
						onClick={ () => window.location.reload() }
						type="button"
					>
						<RefreshCwIcon
							aria-hidden="true"
							data-icon="inline-start"
						/>
						{ copy.setupLinkTryAgain }
					</Button>
				) : null }
				{ "error" === link.state ? (
					// MoraWP may not read setup links yet: the standard way works.
					<ActionForm
						actionName="morawp_start_connection"
						bootstrap={ bootstrap }
						newTab
						nonce={ bootstrap.actions.startNonce }
						reloadWhenStarted
						variant="outline"
					>
						{ copy.setupLinkStandardConnect }
					</ActionForm>
				) : null }
				{ canDismiss ? (
					<SetupForm
						action="morawp_setup_dismiss"
						bootstrap={ bootstrap }
						nonce={ link.nonces.dismiss }
						tokenRef={ link.tokenRef }
						variant="ghost"
					>
						{ copy.setupLinkDismiss }
					</SetupForm>
				) : null }
			</ActionRow>
		</StateCard>
	);
}

/**
 * The page while a setup link waits for an administrator. A link that only
 * the standard flow can finish ("unsupported", "invalid") hands back to the
 * normal Connect screen, which renders under the notice the server queued.
 *
 * @param props           Props.
 * @param props.bootstrap The page state.
 * @param props.link      The stored link the server previewed.
 */
export function SetupLinkView( {
	bootstrap,
	link,
}: {
	bootstrap: Bootstrap;
	link: SetupLink;
} ) {
	return (
		<>
			{ "preview" === link.state && link.preview ? (
				<SetupPreview
					bootstrap={ bootstrap }
					link={ link }
					preview={ link.preview }
				/>
			) : (
				<SetupProblem bootstrap={ bootstrap } link={ link } />
			) }
		</>
	);
}

/**
 * Ask MoraWP again to finish a setup link's connection. It only ever resends
 * what MoraWP says is safe; an uncertain answer stops every further try.
 *
 * @param bootstrap The page state.
 * @param progress  What the last status check said about the setup.
 * @param onResult  Receives the new setup progress.
 */
export function useSetupRetry(
	bootstrap: Bootstrap,
	progress: SetupProgress,
	onResult: ( next: SetupProgress ) => void,
) {
	const pending = bootstrap.pendingConnection;
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( "" );
	const autoTried = useRef( false );
	const canAsk =
		Boolean(
			pending?.setupMode && pending.tokenRef && pending.nonces?.retry,
		) &&
		progress.canRetry &&
		"uncertain" !== progress.recovery &&
		( null !== progress.recovery || progress.approvalPending );

	const retry = React.useCallback( () => {
		if ( busy || ! pending?.tokenRef || ! pending.nonces?.retry ) {
			return;
		}
		setBusy( true );
		setError( "" );
		void ajaxPost(
			"morawp_setup_retry",
			pending.nonces.retry,
			{ token_ref: pending.tokenRef },
			{
				url: bootstrap.actions.ajaxUrl,
				nonceField: "_wpnonce",
				parseHttpErrors: true,
				timeoutMs: 30000,
			},
		)
			.then( ( { payload } ) => {
				if ( payload?.success ) {
					if ( "connected" === payload.data?.state ) {
						window.location.reload();
						return;
					}
					onResult( {
						approvalPending: false,
						canRetry: progress.canRetry,
						recovery: null,
						failureMessage: null,
					} );
					return;
				}
				if ( "uncertain" === payload?.data?.setupRecovery ) {
					onResult( { ...progress, recovery: "uncertain" } );
				}
				if ( "morawp_setup_not_found" === payload?.data?.code ) {
					window.location.reload();
					return;
				}
				setError(
					payload?.data?.message || bootstrap.copy.setupLinkError,
				);
			} )
			.catch( () => setError( bootstrap.copy.setupLinkError ) )
			.finally( () => setBusy( false ) );
	}, [ bootstrap, busy, onResult, pending, progress ] );

	// MoraWP never sent the callback: one automatic try, then the button.
	useEffect( () => {
		if (
			canAsk &&
			"redeliver" === progress.recovery &&
			! autoTried.current
		) {
			autoTried.current = true;
			retry();
		}
	}, [ canAsk, progress.recovery, retry ] );

	return { busy, canAsk, error, retry };
}

// Whether the setup link screen replaces the normal Connect screen.
export function showsSetupLink( link: SetupLink | null | undefined ) {
	return Boolean(
		link &&
			"unsupported" !== link.state &&
			"invalid" !== link.state &&
			"blocked_by_pending" !== link.state,
	);
}
