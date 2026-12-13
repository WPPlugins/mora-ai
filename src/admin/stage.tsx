import * as React from "react";
import type { ReactNode } from "react";

import { Button } from "@morawp/ui/button";
import {
	Loader2Icon,
	PlugIcon,
	RefreshCwIcon,
} from "@morawp/ui/icons";
import { ConnectionDiagnostics } from "../connection-diagnostics";
import { FixPanel, SceneStage } from "./scenes";
import type { FixStep } from "./scenes";
import type { Bootstrap } from "./types";

// Before connecting, the screen is in exactly one of these moments.
export type ConnectStage =
	| "fresh"
	| "blocked"
	| "waiting"
	| "finishing"
	| "failed"
	| "held"
	| "expired";

// After connecting, the card answers one question: can Agents use this website?
export type ConnectedStage =
	| "setup"
	| "healthy"
	| "checking"
	| "unreachable"
	| "reconnect"
	| "secret"
	| "blocked"
	| "paused"
	| "copy";

export type Icon = typeof PlugIcon;

export interface StageText {
	body: string;
	title: string;
}

export function checksWith( bootstrap: Bootstrap, status: string ) {
	return bootstrap.diagnostics.checks.filter(
		( check ) => status === check.status,
	);
}

export function siteAddress( bootstrap: Bootstrap ) {
	return bootstrap.siteAddress.replace( /^https?:\/\//, "" );
}

// The first blocking check decides the card; Troubleshoot lists every one.
export function blockedText( bootstrap: Bootstrap ): StageText {
	const { copy } = bootstrap;
	const check = checksWith( bootstrap, "blocked" )[ 0 ];
	if ( "https" === check?.id ) {
		return {
			title: copy.blockerHttpsTitle,
			body: copy.blockerHttpsDescription,
		};
	}
	if ( "account" === check?.id ) {
		return {
			title: copy.blockerAccountTitle,
			body: copy.blockerAccountDescription,
		};
	}
	if ( check ) {
		return {
			title: check.title,
			// The next step leads the steps beside it.
			body: check.message,
		};
	}
	// An unreadable saved connection also stops a new one, with no check to name.
	if ( bootstrap.runtimeSecretUnavailable ) {
		return {
			title: copy.secretTitle,
			body: bootstrap.runtimeSecretMessage,
		};
	}
	const blocker = bootstrap.blockers[ 0 ];
	return { title: blocker?.title ?? "", body: blocker?.message ?? "" };
}

export const TONE = {
	attention: "var(--warning)",
	neutral: "var(--muted-foreground)",
	progress: "var(--morawp-orange)",
	success: "var(--success)",
};

/** The other half of a state: a picture of the screen it happens on, or what to do. */
export type StateSide =
	| { kind: "picture"; node: ReactNode }
	| { kind: "steps"; node: ReactNode };

// Every state is one page: where things stand and the way on at the start,
// and beside it either a picture of the screen it happens on or the steps
// that fix it. Both start at the same line, so moving from one state to the
// next keeps the title in place. A picture is decoration and leaves small
// screens; steps are the page's content and stay.
export function StateCard( {
	body,
	children,
	footer,
	mark,
	meta,
	side,
	title,
}: {
	body: string;
	children?: ReactNode;
	footer?: ReactNode;
	mark: ReactNode;
	/** One quiet status line under the body, such as the time left. */
	meta?: ReactNode;
	side?: StateSide;
	title: string;
} ) {
	return (
		<section
			className={
				side
					? "grid items-start gap-10 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] lg:items-center lg:gap-16"
					: "grid max-w-[640px] items-start"
			}
		>
			{ /* The actions belong to the text above them: 20px under the body
			(about 24px to the eye, with the line height), no farther than the mark
			is from the title, so mark, text and action read as one block. Beside a
			picture or a fix panel the block is centred on it. */ }
			<div className="grid min-w-0 gap-5 text-start">
				<div className="grid gap-6">
					{ mark }
					<div className="grid gap-2">
						<h1 className="m-0 p-0 text-[length:var(--text-2xl)] font-semibold leading-[1.25] text-foreground">
							{ title }
						</h1>
						<p className="m-0 max-w-[52ch] text-[length:var(--text-base)] leading-relaxed text-muted-foreground">
							{ body }
						</p>
						{ meta ? <div className="pt-1">{ meta }</div> : null }
					</div>
				</div>
				{ children || footer ? (
					<div className="grid gap-4">
						{ children ? <div>{ children }</div> : null }
						{ footer }
					</div>
				) : null }
			</div>
			{ "picture" === side?.kind ? (
				<SceneStage className="hidden min-h-[380px] rounded-[var(--radius-card)] py-10 md:grid">
					<div className="grid w-full place-items-center">
						{ side.node }
					</div>
				</SceneStage>
			) : null }
			{ "steps" === side?.kind ? (
				<div className="min-w-0">{ side.node }</div>
			) : null }
		</section>
	);
}

// A live status beside the body: a soft pulse while something waits.
export function StatusLine( {
	children,
	pulse = true,
	tone,
}: {
	children: ReactNode;
	/** Off for a status that only reports, such as a failed check. */
	pulse?: boolean;
	tone: string;
} ) {
	return (
		<p className="m-0 flex items-center gap-2 text-[length:var(--text-sm)] tabular-nums text-muted-foreground">
			<span aria-hidden="true" className="relative grid size-2">
				{ pulse ? (
					<span
						className="absolute inset-0 animate-ping rounded-full opacity-60 motion-reduce:animate-none"
						style={ { background: tone } }
					/>
				) : null }
				<span
					className="relative size-2 rounded-full"
					style={ { background: tone } }
				/>
			</span>
			{ children }
		</p>
	);
}

// The steps that clear the first blocking check, ending with checking again.
export function blockedSteps( bootstrap: Bootstrap ): FixStep[] {
	const { copy } = bootstrap;
	const check = checksWith( bootstrap, "blocked" )[ 0 ];
	const again = { title: copy.fixCheckAgain };
	if ( "https" === check?.id ) {
		return [
			{
				title: copy.fixHttpsCertificate,
				description: copy.fixHttpsCertificateDetail,
			},
			{
				title: copy.fixHttpsAddress,
				description: copy.fixHttpsAddressDetail,
			},
			again,
		];
	}
	if ( "account" === check?.id ) {
		return [
			{ title: copy.fixAccountAsk },
			{ title: copy.fixAccountConnect },
		];
	}
	if ( check?.next ) {
		return [ { title: check.next }, again ];
	}
	return [ { title: copy.fixTroubleshoot }, again ];
}

export function BlockedFix( { bootstrap }: { bootstrap: Bootstrap } ) {
	const { copy } = bootstrap;
	const account = "account" === checksWith( bootstrap, "blocked" )[ 0 ]?.id;
	return (
		<FixPanel
			action={
				account ? undefined : (
					<Button onClick={ () => window.location.reload() }>
						<RefreshCwIcon
							aria-hidden="true"
							data-icon="inline-start"
						/>
						{ copy.checkAgain }
					</Button>
				)
			}
			steps={ blockedSteps( bootstrap ) }
			title={ copy.fixTitle }
		/>
	);
}

export function ActionRow( { children }: { children: ReactNode } ) {
	return (
		<div className="flex flex-wrap items-center gap-3">{ children }</div>
	);
}

export function Troubleshoot( { bootstrap }: { bootstrap: Bootstrap } ) {
	return (
		<ConnectionDiagnostics
			actions={ {
				...bootstrap.actions,
				reconnectNonce:
					bootstrap.identityReconnectNonce ||
					bootstrap.actions.reconnectNonce,
			} }
			connected={ bootstrap.connected }
			copy={ bootstrap.copy }
			report={ bootstrap.diagnostics }
		/>
	);
}

export function BlockedActions( { bootstrap }: { bootstrap: Bootstrap } ) {
	const { copy } = bootstrap;
	const blocked = checksWith( bootstrap, "blocked" );
	return (
		<div className="flex flex-col items-start gap-3">
			<ActionRow>
				<Troubleshoot bootstrap={ bootstrap } />
			</ActionRow>
			{ blocked.length > 1 ? (
				<p className="text-[length:var(--text-xs)] text-muted-foreground">
					{ copy.moreToFix }
				</p>
			) : null }
		</div>
	);
}

export function Working( { label }: { label: string } ) {
	return (
		<span className="inline-flex items-center gap-2 text-[length:var(--text-sm)] text-muted-foreground">
			<Loader2Icon
				aria-hidden="true"
				className="size-4 animate-spin motion-reduce:animate-none"
			/>
			{ label }
		</span>
	);
}

