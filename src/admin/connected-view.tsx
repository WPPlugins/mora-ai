import * as React from "react";
import { useState } from "@wordpress/element";

import {
	AlertDialog,
	AlertDialogAction,
	AlertDialogCancel,
	AlertDialogContent,
	AlertDialogDescription,
	AlertDialogFooter,
	AlertDialogHeader,
	AlertDialogMedia,
	AlertDialogTitle,
} from "@morawp/ui/alert-dialog";
import { Button } from "@morawp/ui/button";
import { cn } from "@morawp/ui/utils";
import {
	CircleAlertIcon,
	ExternalLinkIcon,
	Loader2Icon,
	LogOutIcon,
	RefreshCwIcon,
	TriangleAlertIcon,
	CopyIcon,
} from "@morawp/ui/icons";
import { ActionForm, ExternalButton } from "./action-controls";
import { DropdownMenuItem } from "@morawp/ui/dropdown-menu";
import { screenDirection } from "./direction";
import { isReadableTime, timeAgo } from "./format";
import { setupStalled, SetupSteps } from "./setup-progress";
import type { ConnectedStage, StageText, StateSide } from "./stage";
import {
	checksWith,
	siteAddress,
	blockedText,
	TONE,
	StateCard,
	ActionRow,
	Troubleshoot,
	BlockedActions,
	BlockedFix,
} from "./stage";
import { AgentChat, ApprovalWindow, ConnectionMark, FixPanel } from "./scenes";
import type { MarkBadge } from "./scenes";
import { SuccessMark } from "./success-mark";
import type { AgentAccessBlock, Bootstrap } from "./types";

function DisconnectDialog( {
	bootstrap,
	onOpenChange,
	open,
}: {
	bootstrap: Bootstrap;
	onOpenChange: ( open: boolean ) => void;
	open: boolean;
} ) {
	const { copy } = bootstrap;
	const [ loading, setLoading ] = useState( false );

	return (
		<AlertDialog onOpenChange={ onOpenChange } open={ open }>
			<AlertDialogContent
				className="morawp-app morawp-dialog-surface"
				dir={ screenDirection() }
			>
				<AlertDialogHeader>
					<AlertDialogMedia>
						<CircleAlertIcon aria-hidden="true" />
					</AlertDialogMedia>
					<AlertDialogTitle>
						{ copy.disconnectTitle }
					</AlertDialogTitle>
					<AlertDialogDescription>
						{ copy.disconnectDescription }
					</AlertDialogDescription>
				</AlertDialogHeader>
				<AlertDialogFooter>
					<AlertDialogCancel>{ copy.cancel }</AlertDialogCancel>
					<form
						action={ bootstrap.actions.url }
						method="post"
						onSubmit={ () => setLoading( true ) }
					>
						<input
							name="action"
							type="hidden"
							value="morawp_disconnect"
						/>
						<input
							name="_wpnonce"
							type="hidden"
							value={ bootstrap.actions.disconnectNonce }
						/>
						<AlertDialogAction
							loading={ loading }
							type="submit"
							variant="destructive"
						>
							{ copy.disconnect }
						</AlertDialogAction>
					</form>
				</AlertDialogFooter>
			</AlertDialogContent>
		</AlertDialog>
	);
}

const AGENT_ACCESS_COPY: Record< AgentAccessBlock, string > = {
	website: "agentAccessWebsite",
	workspace: "agentAccessWorkspace",
};

function connectedStage( bootstrap: Bootstrap ): ConnectedStage {
	if ( bootstrap.runtimeSecretUnavailable ) {
		return "secret";
	}
	if ( bootstrap.needsReconnect ) {
		return "reconnect";
	}
	// The first setup shows only its steps, the same ones MoraWP shows.
	if ( bootstrap.setup && "ready" !== bootstrap.setup.phase ) {
		return "setup";
	}
	// A security plugin or lost HTTPS can block a website that was connected.
	if ( checksWith( bootstrap, "blocked" ).length ) {
		return "blocked";
	}
	if ( bootstrap.agentAccessBlock ) {
		return "paused";
	}
	if ( bootstrap.copyDecisionPending ) {
		return "copy";
	}
	if ( bootstrap.verificationPending ) {
		return "checking";
	}
	return "warning" === bootstrap.status.tone ? "unreachable" : "healthy";
}

// Out of checks says so; a slow first setup offers Check now while it continues.
function setupBody( bootstrap: Bootstrap ) {
	const { copy } = bootstrap;
	if ( bootstrap.setupGaveUp ) {
		return copy.setupTimedOut;
	}
	return bootstrap.verificationStalled
		? copy.setupSlow
		: copy.setupDescription;
}

function connectedText(
	bootstrap: Bootstrap,
	stage: ConnectedStage,
): StageText {
	const { copy } = bootstrap;
	switch ( stage ) {
		case "secret":
			return {
				title: copy.secretTitle,
				body: bootstrap.runtimeSecretMessage,
			};
		case "reconnect":
			return {
				title: copy.repairTitle,
				body: bootstrap.identityReconnectNonce
					? copy.identityRepairDescription
					: copy.repairDescription,
			};
		case "blocked":
			return blockedText( bootstrap );
		case "paused":
			return {
				title: copy.agentAccessTitle,
				body: bootstrap.agentAccessBlock
					? copy[ AGENT_ACCESS_COPY[ bootstrap.agentAccessBlock ] ]
					: "",
			};
		case "copy":
			return {
				title: copy.copyDecisionTitle,
				body: copy.copyDecisionDescription,
			};
		case "setup":
			return setupStalled( bootstrap )
				? {
						title: copy.setupStalledTitle,
						body:
							bootstrap.setupFailureMessage || copy.setupTimedOut,
				  }
				: {
						title: copy.setupTitle,
						body: setupBody( bootstrap ),
				  };
		case "checking":
			return {
				title: copy.checkingTitle,
				body: bootstrap.verificationMessage,
			};
		case "unreachable":
			return {
				title: copy.unreachableTitle,
				body: bootstrap.verificationMessage,
			};
		default:
			return {
				title: copy.connectedTitle,
				// Where and when sit in the facts under the card; a check with no answer yet says why.
				body: isReadableTime( bootstrap.lastHeardAt )
					? copy.connectedReady
					: `${ copy.connectedReady } ${ bootstrap.verificationMessage }`.trim(),
			};
	}
}

// When MoraWP last heard from the website. Under a minute reads "just now":
// the relative format would say "now", which does not fit the sentence.
function lastHeard( bootstrap: Bootstrap, at: string ) {
	const { copy, locale } = bootstrap;
	return Date.now() - Date.parse( at ) < 60000
		? copy.lastHeardJustNow
		: copy.lastHeard.replace( "%s", timeAgo( at, locale ) );
}

// The badge on the website's corner. Built when drawn, since TONE comes
// from another module.
function connectedBadge( stage: ConnectedStage, stalled: boolean ): MarkBadge {
	if ( ! stalled && ( "setup" === stage || "checking" === stage ) ) {
		return { icon: Loader2Icon, spin: true, tone: TONE.progress };
	}
	if ( "paused" === stage ) {
		return { icon: CircleAlertIcon, tone: TONE.attention };
	}
	if ( "copy" === stage ) {
		return { icon: CopyIcon, tone: TONE.attention };
	}
	return { icon: TriangleAlertIcon, tone: TONE.attention };
}

// The steps when MoraWP can't reach the website, ending with Check now.
function ReachFix( { bootstrap }: { bootstrap: Bootstrap } ) {
	const { copy } = bootstrap;
	return (
		<FixPanel
			action={ <CheckNow bootstrap={ bootstrap } variant="default" /> }
			steps={ [
				{ title: copy.fixOnline, description: copy.fixOnlineDetail },
				{ title: copy.fixAllow, description: copy.fixAllowDetail },
				{ title: copy.fixCheckNow },
			] }
			title={ copy.fixTitle }
		/>
	);
}

// Decided in MoraWP: open it there.
function MoraWPFix( {
	bootstrap,
	step,
}: {
	bootstrap: Bootstrap;
	step: string;
} ) {
	const { copy } = bootstrap;
	return (
		<FixPanel
			action={ <OpenInMoraWP bootstrap={ bootstrap } /> }
			steps={ [ { title: copy.fixOpenMoraWP }, { title: step } ] }
			title={ copy.fixTitle }
		/>
	);
}

function connectedSide(
	bootstrap: Bootstrap,
	stage: ConnectedStage,
	stalled: boolean,
): StateSide {
	const { copy } = bootstrap;
	const address = siteAddress( bootstrap );
	switch ( stage ) {
		case "setup":
			return stalled
				? { kind: "steps", node: <ReachFix bootstrap={ bootstrap } /> }
				: {
						kind: "picture",
						node: (
							<ApprovalWindow
								address={ address }
								copy={ bootstrap.copy }
								state="finishing"
							/>
						),
				  };
		case "unreachable":
			return {
				kind: "steps",
				node: <ReachFix bootstrap={ bootstrap } />,
			};
		case "checking":
			return bootstrap.verificationStalled
				? { kind: "steps", node: <ReachFix bootstrap={ bootstrap } /> }
				: {
						kind: "picture",
						node: <AgentChat address={ address } copy={ copy } />,
				  };
		case "blocked":
			return {
				kind: "steps",
				node: <BlockedFix bootstrap={ bootstrap } />,
			};
		case "reconnect":
			return {
				kind: "steps",
				node: (
					<FixPanel
						action={
							<ActionForm
								actionName="morawp_reconnect"
								bootstrap={ bootstrap }
								nonce={
									bootstrap.identityReconnectNonce ||
									bootstrap.actions.reconnectNonce
								}
							>
								{ copy.reconnect }
							</ActionForm>
						}
						steps={ [
							{ title: copy.fixReconnectStart },
							{ title: copy.fixReconnectApprove },
						] }
						title={ copy.fixTitle }
					/>
				),
			};
		case "secret":
			return {
				kind: "steps",
				node: <SecretFix bootstrap={ bootstrap } />,
			};
		case "paused":
			return {
				kind: "steps",
				node: (
					<MoraWPFix
						bootstrap={ bootstrap }
						step={ copy.fixPausedWhy }
					/>
				),
			};
		case "copy":
			return {
				kind: "steps",
				node: (
					<MoraWPFix
						bootstrap={ bootstrap }
						step={ copy.fixCopyChoose }
					/>
				),
			};
		default:
			return {
				kind: "picture",
				node: <AgentChat address={ address } copy={ copy } />,
			};
	}
}

function OpenInMoraWP( { bootstrap }: { bootstrap: Bootstrap } ) {
	const { copy, links } = bootstrap;
	return (
		<ExternalButton
			href={ links.siteDashboard || links.dashboard }
			variant="default"
		>
			{ copy.openInMoraWP }
			<ExternalLinkIcon aria-hidden="true" data-icon="inline-end" />
		</ExternalButton>
	);
}

function CheckNow( {
	bootstrap,
	size = "default",
	variant,
}: {
	bootstrap: Bootstrap;
	size?: "default" | "sm";
	variant: "default" | "ghost";
} ) {
	return (
		<ActionForm
			actionName="morawp_sync_status"
			bootstrap={ bootstrap }
			nonce={ bootstrap.actions.syncNonce }
			size={ size }
			variant={ variant }
		>
			<RefreshCwIcon aria-hidden="true" data-icon="inline-start" />
			{ bootstrap.copy.checkNow }
		</ActionForm>
	);
}

// When MoraWP last heard from the website, with Check now beside it when the
// connection works, under the main action.
function LastHeard( {
	bootstrap,
	canCheck,
}: {
	bootstrap: Bootstrap;
	canCheck: boolean;
} ) {
	// A working connection gets one pill: a green dot, the time, and Check now
	// as its own end. Beside a problem it is a plain line with a grey dot, so
	// it does not read as a second button. A line above sets it apart from the
	// main action, like the promises under Connect.
	return (
		<div className="mt-4 border-t border-border pt-6">
			<div
				className={ cn(
					"inline-flex w-fit max-w-full items-center gap-2 text-[length:var(--text-sm)] leading-5 text-muted-foreground",
					canCheck &&
						"rounded-full border border-border bg-card py-0.5 pe-0.5 ps-3.5",
				) }
			>
				<span
					aria-hidden="true"
					className="size-1.5 shrink-0 rounded-full"
					style={ {
						background: canCheck ? TONE.success : TONE.neutral,
					} }
				/>
				<p className="m-0 min-w-0">
					{ lastHeard( bootstrap, bootstrap.lastHeardAt ) }
				</p>
				{ canCheck ? (
					<>
						<span
							aria-hidden="true"
							className="h-4 w-px bg-border"
						/>
						<CheckNow
							bootstrap={ bootstrap }
							size="sm"
							variant="ghost"
						/>
					</>
				) : null }
			</div>
		</div>
	);
}

// Changed security keys are fixed by a fresh connection: disconnecting works
// without the secret, and the next connection replaces the old one in MoraWP.
// Any other cause (a damaged setting, missing encryption) needs support first.
function SecretFix( { bootstrap }: { bootstrap: Bootstrap } ) {
	const { copy } = bootstrap;
	const keysChanged = bootstrap.runtimeSecretKeysChanged;
	const [ disconnectOpen, setDisconnectOpen ] = useState( false );
	const support = (
		<ExternalButton
			href={ bootstrap.links.support }
			variant={ keysChanged ? "outline" : "default" }
		>
			{ copy.contactSupport }
			<ExternalLinkIcon aria-hidden="true" data-icon="inline-end" />
		</ExternalButton>
	);
	return (
		<FixPanel
			action={
				keysChanged ? (
					<>
						<Button onClick={ () => setDisconnectOpen( true ) }>
							{ copy.disconnect }
						</Button>
						{ support }
						<DisconnectDialog
							bootstrap={ bootstrap }
							onOpenChange={ setDisconnectOpen }
							open={ disconnectOpen }
						/>
					</>
				) : (
					support
				)
			}
			steps={
				keysChanged
					? [
							{ title: copy.fixSecretDisconnect },
							{ title: copy.fixSecretConnect },
					  ]
					: [ { title: copy.fixSecretSupport } ]
			}
			title={ copy.fixTitle }
		/>
	);
}

// Paused, a copy to decide and a running check have nothing to do here.
function hasActions( bootstrap: Bootstrap, stage: ConnectedStage ) {
	if ( "checking" === stage ) {
		return Boolean( bootstrap.verificationStalled );
	}
	return "paused" !== stage && "copy" !== stage;
}

// Under the title: the setup's steps, or Troubleshoot beside the fix.
function ConnectedActions( {
	bootstrap,
	stage,
}: {
	bootstrap: Bootstrap;
	stage: ConnectedStage;
} ) {
	switch ( stage ) {
		case "setup":
			return (
				<div className="grid gap-6">
					<SetupSteps bootstrap={ bootstrap } />
					{ setupStalled( bootstrap ) ? (
						<ActionRow>
							<Troubleshoot bootstrap={ bootstrap } />
						</ActionRow>
					) : null }
				</div>
			);
		case "blocked":
			return <BlockedActions bootstrap={ bootstrap } />;
		case "healthy":
			return (
				<ActionRow>
					<OpenInMoraWP bootstrap={ bootstrap } />
				</ActionRow>
			);
		default:
			// The fix beside it holds the main action.
			return (
				<ActionRow>
					<Troubleshoot bootstrap={ bootstrap } />
				</ActionRow>
			);
	}
}

// Website changes wait until the website is connected and set up.
export function websiteMenuAvailable( bootstrap: Bootstrap ) {
	return (
		bootstrap.connected &&
		( "setup" !== connectedStage( bootstrap ) || setupStalled( bootstrap ) )
	);
}

// This website's row in the Workspace menu, and the confirmation it opens.
// The confirmation lives outside the menu, which closes when the row is picked.
export function useWebsiteMenu( bootstrap: Bootstrap ) {
	const [ disconnectOpen, setDisconnectOpen ] = useState( false );
	const items = (
		<DropdownMenuItem
			onClick={ () => setDisconnectOpen( true ) }
			variant="destructive"
		>
			<LogOutIcon aria-hidden="true" />
			{ bootstrap.copy.disconnect }
		</DropdownMenuItem>
	);
	const dialogs = (
		<DisconnectDialog
			bootstrap={ bootstrap }
			onOpenChange={ setDisconnectOpen }
			open={ disconnectOpen }
		/>
	);
	return { items, dialogs };
}

export function ConnectedView( { bootstrap }: { bootstrap: Bootstrap } ) {
	const stage = connectedStage( bootstrap );
	const text = connectedText( bootstrap, stage );
	// A stalled setup, or one past its follow-up checks, needs the owner.
	const stalled =
		"setup" === stage &&
		( setupStalled( bootstrap ) ||
			Boolean( bootstrap.verificationStalled ) );
	// A check past its follow-ups shows the fix steps, so its badge stops spinning.
	const waitingOnOwner =
		stalled ||
		( "checking" === stage && Boolean( bootstrap.verificationStalled ) );
	const heard = "setup" !== stage && isReadableTime( bootstrap.lastHeardAt );
	// The card settles in once when the setup hands over to the connected view.
	const [ handedOver, setHandedOver ] = useState( false );
	const [ setupSeen, setSetupSeen ] = useState( "setup" === stage );
	if ( "setup" === stage && ! setupSeen ) {
		setSetupSeen( true );
	}
	if ( "setup" !== stage && setupSeen && ! handedOver ) {
		setHandedOver( true );
	}

	return (
		<>
			<div
				className={ handedOver ? "morawp-step-swap" : undefined }
				key={ handedOver ? "connected" : "card" }
			>
				<StateCard
					body={ text.body }
					footer={
						heard ? (
							<LastHeard
								bootstrap={ bootstrap }
								canCheck={ "healthy" === stage }
							/>
						) : null
					}
					mark={
						"healthy" === stage ? (
							<SuccessMark />
						) : (
							<ConnectionMark
								badge={ connectedBadge(
									stage,
									waitingOnOwner,
								) }
							/>
						)
					}
					side={ connectedSide( bootstrap, stage, stalled ) }
					title={ text.title }
				>
					{ hasActions( bootstrap, stage ) ? (
						<ConnectedActions
							bootstrap={ bootstrap }
							stage={ stage }
						/>
					) : null }
				</StateCard>
			</div>
		</>
	);
}
