import * as React from "react";

import { Button } from "@morawp/ui/button";
import { Alert, AlertTitle } from "@morawp/ui/alert";
import {
	CircleAlertIcon,
	ClockIcon,
	ExternalLinkIcon,
	Loader2Icon,
	PlugIcon,
	RefreshCwIcon,
	ShieldIcon,
	SlidersHorizontalIcon,
	TriangleAlertIcon,
} from "@morawp/ui/icons";
import { ActionForm } from "./action-controls";
import { formatTimeLeft } from "./format";
import type { ConnectStage, Icon, StageText, StateSide } from "./stage";
import {
	checksWith,
	siteAddress,
	blockedText,
	TONE,
	StateCard,
	StatusLine,
	ActionRow,
	Troubleshoot,
	BlockedActions,
	BlockedFix,
} from "./stage";
import { SetupLinkView, showsSetupLink, useSetupRetry } from "./setup-link";
import { SetupSteps } from "./setup-progress";
import { usePendingConnection } from "./status-hooks";
import {
	AgentChat,
	AgentStack,
	ApprovalWindow,
	ConnectionMark,
} from "./scenes";
import type { MarkBadge } from "./scenes";
import { useWelcomeTour, WelcomeTour } from "./welcome-tour";
import type { Bootstrap, SetupProgress } from "./types";

function useConnectStage( bootstrap: Bootstrap ) {
	const pending = usePendingConnection( bootstrap );
	let stage: ConnectStage = "fresh";
	if ( "waiting" === pending.state ) {
		stage = "waiting";
	} else if ( "finishing" === pending.state ) {
		stage = "finishing";
	} else if ( "callback_failed" === pending.state ) {
		stage = "failed";
	} else if ( "held" === pending.state ) {
		stage = "held";
	} else if (
		bootstrap.diagnostics.blockingCount > 0 ||
		! bootstrap.canStartConnection
	) {
		stage = "blocked";
	} else if (
		"expired" === pending.state ||
		( null === pending.state && bootstrap.pendingExpired )
	) {
		stage = "expired";
	}
	// A newer start that never reached Gateway left this request behind:
	// it can no longer be cancelled from here, only replaced.
	if (
		bootstrap.pendingConnection?.stale &&
		( "waiting" === stage || "failed" === stage )
	) {
		stage = "expired";
	}
	return { pending, stage };
}

function connectText(
	bootstrap: Bootstrap,
	stage: ConnectStage,
	setup: SetupProgress,
): StageText {
	const { copy } = bootstrap;
	// A setup link needs no approval in MoraWP: only the finishing steps show.
	if (
		bootstrap.pendingConnection?.setupMode &&
		( "waiting" === stage || "finishing" === stage || "failed" === stage )
	) {
		if ( setup.failureMessage ) {
			return {
				title: copy.setupLinkFailedTitle,
				body: setup.failureMessage,
			};
		}
		return {
			title: copy.setupLinkWaitingTitle,
			body:
				"uncertain" === setup.recovery
					? copy.setupLinkUncertain
					: copy.setupLinkWaitingDescription,
		};
	}
	switch ( stage ) {
		case "blocked":
			return blockedText( bootstrap );
		case "waiting":
			return {
				title: copy.pendingTitle,
				body: copy.pendingDescription.replace(
					"%s",
					siteAddress( bootstrap ),
				),
			};
		case "finishing":
			return {
				title: copy.pendingFinishingTitle,
				body: copy.pendingFinishingDescription,
			};
		case "failed":
			return {
				title: copy.callbackFailedTitle,
				body: copy.callbackFailedDescription,
			};
		case "held":
			return {
				title: copy.pendingHeldTitle,
				body: copy.pendingHeldDescription,
			};
		case "expired":
			if ( bootstrap.pendingConnection?.stale ) {
				return {
					title: copy.pendingStaleTitle,
					body: copy.pendingStaleDescription,
				};
			}
			return {
				title: copy.pendingExpiredTitle,
				body: copy.pendingExpiredDescription,
			};
		default:
			return { title: copy.connectTitle, body: copy.connectDescription };
	}
}

// The badge on the website's corner. Built when drawn, since TONE comes
// from another module.
function connectBadge(
	setupRunning: boolean,
	stage: ConnectStage,
): MarkBadge | undefined {
	if ( setupRunning || "finishing" === stage ) {
		return { icon: Loader2Icon, spin: true, tone: TONE.progress };
	}
	switch ( stage ) {
		case "blocked":
			return { icon: TriangleAlertIcon, tone: TONE.attention };
		case "failed":
			return { icon: CircleAlertIcon, tone: TONE.attention };
		case "waiting":
			return { icon: ClockIcon, tone: TONE.progress };
		case "held":
		case "expired":
			return { icon: ClockIcon, tone: TONE.neutral };
		default:
			return undefined;
	}
}

// Beside each moment: the MoraWP page it waits on, or the steps that fix it.
function connectSide(
	bootstrap: Bootstrap,
	stage: ConnectStage,
	setupWaiting: boolean,
	setupFailed: boolean,
): StateSide | undefined {
	if ( setupFailed ) {
		return undefined;
	}
	const address = siteAddress( bootstrap );
	if ( setupWaiting || "finishing" === stage ) {
		return {
			kind: "picture",
			node: (
				<ApprovalWindow
					address={ address }
					copy={ bootstrap.copy }
					state="finishing"
				/>
			),
		};
	}
	switch ( stage ) {
		case "fresh":
			return {
				kind: "picture",
				node: <AgentChat address={ address } copy={ bootstrap.copy } />,
			};
		case "blocked":
			return {
				kind: "steps",
				node: <BlockedFix bootstrap={ bootstrap } />,
			};
		case "waiting":
		case "failed":
			return {
				kind: "picture",
				node: (
					<ApprovalWindow
						address={ address }
						copy={ bootstrap.copy }
						state="open"
					/>
				),
			};
		default:
			return {
				kind: "picture",
				node: (
					<ApprovalWindow
						address={ address }
						copy={ bootstrap.copy }
						state="expired"
					/>
				),
			};
	}
}

function CancelRequest( { bootstrap }: { bootstrap: Bootstrap } ) {
	return (
		<form action={ bootstrap.actions.url } method="post">
			<input
				name="action"
				type="hidden"
				value="morawp_cancel_connection"
			/>
			<input
				name="_wpnonce"
				type="hidden"
				value={ bootstrap.actions.cancelNonce }
			/>
			{ /* Cancels only the attempt this page shows, never a newer one. */ }
			<input
				name="attempt_seq"
				type="hidden"
				value={ bootstrap.pendingConnection?.attemptSeq ?? "" }
			/>
			<Button type="submit" variant="ghost">
				{ bootstrap.copy.cancel }
			</Button>
		</form>
	);
}

function OpenApproval( {
	bootstrap,
	label,
}: {
	bootstrap: Bootstrap;
	label: string;
} ) {
	return (
		<ActionForm
			actionName="morawp_open_approval"
			bootstrap={ bootstrap }
			newTab
			nonce={ bootstrap.actions.openApprovalNonce }
		>
			{ label }
			<ExternalLinkIcon aria-hidden="true" data-icon="inline-end" />
		</ActionForm>
	);
}

function StartConnection( {
	bootstrap,
	again,
}: {
	bootstrap: Bootstrap;
	again: boolean;
} ) {
	const StartIcon = again ? RefreshCwIcon : PlugIcon;
	return (
		<ActionForm
			actionName="morawp_start_connection"
			bootstrap={ bootstrap }
			newTab
			nonce={ bootstrap.actions.startNonce }
			reloadWhenStarted
		>
			<StartIcon aria-hidden="true" data-icon="inline-start" />
			{ again ? bootstrap.copy.startAgain : bootstrap.copy.connect }
		</ActionForm>
	);
}

// A setup link's request: finishing, with Try again only when it is safe.
function SetupActions( {
	bootstrap,
	pending,
}: {
	bootstrap: Bootstrap;
	pending: ReturnType< typeof usePendingConnection >;
} ) {
	const { busy, canAsk, error, retry } = useSetupRetry(
		bootstrap,
		pending.setup,
		pending.setSetup,
	);
	if ( pending.setup.failureMessage ) {
		return (
			<Button onClick={ () => window.location.reload() } type="button">
				{ bootstrap.copy.setupLinkStartOver }
			</Button>
		);
	}
	if ( "uncertain" === pending.setup.recovery ) {
		return null;
	}
	return (
		<div className="grid justify-items-start gap-2">
			{ canAsk ? (
				<Button loading={ busy } onClick={ retry } type="button">
					<RefreshCwIcon
						aria-hidden="true"
						data-icon="inline-start"
					/>
					{ bootstrap.copy.setupLinkTryAgain }
				</Button>
			) : null }
			{ error ? (
				<p
					className="m-0 text-[length:var(--text-sm)] text-muted-foreground"
					role="status"
				>
					{ error }
				</p>
			) : null }
		</div>
	);
}

// Approved but not yet connected: the setup's first step is the one running.
const FINISHING: NonNullable< Bootstrap[ "setup" ] > = {
	phase: "setting_up",
	done: { connected: false, details: false, reachable: false },
	stalledStep: null,
	failureReason: null,
	startedAt: "",
};

function ConnectActions( {
	bootstrap,
	canReopen,
	stage,
}: {
	bootstrap: Bootstrap;
	canReopen: boolean;
	stage: ConnectStage;
} ) {
	const { copy } = bootstrap;
	switch ( stage ) {
		case "blocked":
			return <BlockedActions bootstrap={ bootstrap } />;
		case "waiting":
		case "failed":
			return (
				<ActionRow>
					{ canReopen ? (
						<OpenApproval
							bootstrap={ bootstrap }
							label={
								"failed" === stage
									? copy.callbackFailedAction
									: copy.pendingOpenApproval
							}
						/>
					) : null }
					<CancelRequest bootstrap={ bootstrap } />
				</ActionRow>
			);
		case "finishing":
			// Cancelling now would fence out the approved handshake. The steps
			// show how far it got.
			return (
				<SetupSteps bootstrap={ { ...bootstrap, setup: FINISHING } } />
			);
		default:
			return (
				<div className="flex flex-col items-start gap-2.5">
					<StartConnection
						again={ "expired" === stage || "held" === stage }
						bootstrap={ bootstrap }
					/>
					{ "fresh" === stage ? (
						<p className="text-[length:var(--text-xs)] text-muted-foreground">
							{ copy.connectFineprint }
						</p>
					) : null }
				</div>
			);
	}
}

// What connecting gives you: two promises side by side, each on one line.
function PromiseStrip( { copy }: { copy: Record< string, string > } ) {
	const promises: Array< [ Icon, string ] > = [
		[ SlidersHorizontalIcon, copy.promiseAbilities ],
		[ ShieldIcon, copy.promiseSecrets ],
	];
	return (
		<ul className="m-0 mt-4 flex flex-wrap gap-x-8 gap-y-3 border-t border-border p-0 pt-6">
			{ promises.map( ( [ PromiseIcon, text ] ) => (
				<li
					className="m-0 flex items-center gap-2.5 text-[length:var(--text-sm)] text-muted-foreground"
					key={ text }
				>
					<span className="grid size-8 shrink-0 place-items-center rounded-full bg-[var(--inset)] text-foreground">
						<PromiseIcon aria-hidden="true" className="size-4" />
					</span>
					<span className="whitespace-nowrap">{ text }</span>
				</li>
			) ) }
		</ul>
	);
}

// Checks that don't stop a connection but may break it later, said before Connect.
const WARNING_COPY: Record< string, string > = {
	authorization_header: "warnAuthorizationHeader",
	gateway_network: "warnGatewayNetwork",
	https: "warnHttps",
	rest_loopback: "warnRestLoopback",
	rest_restrictions: "warnRestRestrictions",
};

function HeadsUp( { bootstrap }: { bootstrap: Bootstrap } ) {
	const warnings = checksWith( bootstrap, "warning" );
	if ( ! warnings.length ) {
		return null;
	}
	return (
		<div className="flex flex-col items-start gap-3 rounded-[var(--radius-card)] border border-[color-mix(in_srgb,var(--warning)_30%,transparent)] bg-[color-mix(in_srgb,var(--warning)_6%,var(--card))] px-5 py-4">
			<ul className="grid gap-1.5">
				{ warnings.map( ( check ) => (
					<li
						className="flex items-start gap-2 text-[length:var(--text-sm)] text-foreground"
						key={ check.id }
					>
						<TriangleAlertIcon
							aria-hidden="true"
							className="mt-0.5 size-4 shrink-0 text-[var(--warning)]"
						/>
						{ bootstrap.copy[ WARNING_COPY[ check.id ] ] ??
							check.title }
					</li>
				) ) }
			</ul>
			<Troubleshoot bootstrap={ bootstrap } />
		</div>
	);
}

export function ConnectView( { bootstrap }: { bootstrap: Bootstrap } ) {
	const { pending, stage } = useConnectStage( bootstrap );
	const setupMode = Boolean( bootstrap.pendingConnection?.setupMode );
	const link = bootstrap.setupLink;
	const showsLink = ! setupMode && !! link && showsSetupLink( link );
	const tour = useWelcomeTour( "fresh" === stage && ! showsLink );
	if ( showsLink && link ) {
		return <SetupLinkView bootstrap={ bootstrap } link={ link } />;
	}
	const text = connectText( bootstrap, stage, pending.setup );
	const canStart =
		"fresh" === stage || "held" === stage || "expired" === stage;
	const setupWaiting =
		setupMode &&
		( "waiting" === stage || "finishing" === stage || "failed" === stage );
	const setupFailed = setupWaiting && !! pending.setup.failureMessage;
	const { copy } = bootstrap;
	const mark =
		"fresh" === stage ? (
			<AgentStack />
		) : (
			<ConnectionMark
				badge={ connectBadge( setupWaiting && ! setupFailed, stage ) }
			/>
		);

	return (
		<>
			{ ! setupMode && link?.message ? (
				// A link only the standard flow can finish: say why, above Connect.
				<Alert variant="warning">
					<AlertTitle>{ link.message }</AlertTitle>
				</Alert>
			) : null }
			<StateCard
				body={ text.body }
				footer={
					canStart ? (
						<>
							<HeadsUp bootstrap={ bootstrap } />
							{ "fresh" === stage ? (
								<PromiseStrip copy={ copy } />
							) : null }
						</>
					) : null
				}
				mark={ mark }
				meta={
					"waiting" === stage &&
					! setupWaiting &&
					null !== pending.secondsLeft ? (
						<StatusLine tone={ TONE.progress }>
							{ copy.pendingTimeLeft.replace(
								"%s",
								formatTimeLeft( pending.secondsLeft ),
							) }
						</StatusLine>
					) : null
				}
				side={ connectSide(
					bootstrap,
					stage,
					setupWaiting,
					setupFailed,
				) }
				title={ text.title }
			>
				{ setupWaiting ? (
					<SetupActions bootstrap={ bootstrap } pending={ pending } />
				) : (
					<ConnectActions
						bootstrap={ bootstrap }
						canReopen={ pending.canReopen }
						stage={ stage }
					/>
				) }
			</StateCard>
			<WelcomeTour
				bootstrap={ bootstrap }
				onClose={ tour.close }
				open={ tour.open }
			/>
		</>
	);
}
