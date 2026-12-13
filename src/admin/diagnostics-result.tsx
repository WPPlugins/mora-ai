import * as React from "react";
import type { ReactNode } from "react";
import { useState } from "@wordpress/element";
import { Alert, AlertDescription, AlertTitle } from "@morawp/ui/alert";
import { Button } from "@morawp/ui/button";
import {
	Collapsible,
	CollapsibleContent,
	CollapsibleTrigger,
} from "@morawp/ui/collapsible";
import {
	CheckIcon,
	ChevronDownIcon,
	CircleDashedIcon,
	CopyIcon,
} from "@morawp/ui/icons";
import { StatusTag } from "@morawp/ui/status-tag";

export type CheckStatus = "ready" | "blocked" | "warning" | "unknown";

export interface DiagnosticsCheck {
	id: string;
	status: CheckStatus;
	title: string;
	message: string;
	next: string;
	repair: string;
	// The next step is a change only the hosting provider can make.
	forHost?: boolean;
}

type Copy = Record< string, string >;

// Blocked first: those stop MoraWP outright, warnings only might.
const PROBLEM_ORDER: CheckStatus[] = [ "blocked", "warning" ];

const CHEVRON =
	"size-4 shrink-0 text-muted-foreground transition-transform duration-(--duration-fast) group-data-[panel-open]/row:rotate-180 motion-reduce:transition-none";

export function problemsIn( checks: DiagnosticsCheck[] ) {
	return PROBLEM_ORDER.flatMap( ( status ) =>
		checks.filter( ( check ) => check.status === status ),
	);
}

// The Troubleshoot window answers one question: is anything on this website
// stopping MoraWP, and what to do about it. Each problem is one closed row the
// person opens for its explanation and step; checks that passed or could not
// tell stay folded underneath.
export function DiagnosticsResult( {
	checks,
	copy,
	siteAddress,
	renderRepair,
}: {
	checks: DiagnosticsCheck[];
	copy: Copy;
	siteAddress: string;
	renderRepair: ( check: DiagnosticsCheck ) => ReactNode;
} ) {
	const problems = problemsIn( checks );
	const others = checks.filter(
		( check ) => ! PROBLEM_ORDER.includes( check.status ),
	);
	return (
		<>
			{ problems.length ? (
				<Alert variant="warning">
					<AlertTitle>{ copy.diagnosticsFoundTitle }</AlertTitle>
				</Alert>
			) : (
				<Alert variant="success">
					<AlertTitle>{ copy.diagnosticsClearTitle }</AlertTitle>
					<AlertDescription>
						{ copy.diagnosticsClearDescription }
					</AlertDescription>
				</Alert>
			) }
			{ problems.length ? (
				<ul className="divide-y divide-border rounded-[var(--radius-md)] border border-border">
					{ problems.map( ( check ) => (
						<Problem
							check={ check }
							copy={ copy }
							key={ check.id }
							repair={ renderRepair( check ) }
							siteAddress={ siteAddress }
						/>
					) ) }
				</ul>
			) : null }
			{ others.length ? (
				<OtherChecks checks={ others } copy={ copy } />
			) : null }
		</>
	);
}

function Problem( {
	check,
	copy,
	repair,
	siteAddress,
}: {
	check: DiagnosticsCheck;
	copy: Copy;
	repair: ReactNode;
	siteAddress: string;
} ) {
	const blocked = check.status === "blocked";
	return (
		<li>
			<Collapsible>
				{ /* A heading per problem, so screen readers can jump between them. */ }
				<h3>
					<CollapsibleTrigger className="group/row flex w-full cursor-pointer items-center gap-3 px-3.5 py-3 text-start outline-none focus-visible:ring-2 focus-visible:ring-ring">
						<span className="min-w-0 flex-1 text-[length:var(--text-base)] font-medium">
							{ check.title }
						</span>
						<StatusTag tone={ blocked ? "danger" : "warning" }>
							{ blocked
								? copy.diagnosticsBlock
								: copy.diagnosticsWarning }
						</StatusTag>
						<ChevronDownIcon
							aria-hidden="true"
							className={ CHEVRON }
						/>
					</CollapsibleTrigger>
				</h3>
				<CollapsibleContent>
					<div className="flex flex-col gap-2.5 px-3.5 pb-3.5">
						<p className="text-[length:var(--text-sm)] text-muted-foreground">
							{ check.message }
						</p>
						{ check.forHost ? (
							<HostStep
								check={ check }
								copy={ copy }
								siteAddress={ siteAddress }
							/>
						) : null }
						{ ! check.forHost && check.next ? (
							<p className="text-[length:var(--text-sm)]">
								{ check.next }
							</p>
						) : null }
						{ repair }
					</div>
				</CollapsibleContent>
			</Collapsible>
		</li>
	);
}

// What the hosting provider receives: a request they can act on, written to them.
function hostMessage(
	check: DiagnosticsCheck,
	copy: Copy,
	siteAddress: string,
) {
	return [
		copy.diagnosticsHostGreeting.replace(
			/%(?:1\$)?s/,
			siteAddress || window.location.host,
		),
		`${ check.title }\n${ check.message }`,
		check.next,
		copy.diagnosticsHostThanks,
	]
		.filter( Boolean )
		.join( "\n\n" );
}

function HostStep( {
	check,
	copy,
	siteAddress,
}: {
	check: DiagnosticsCheck;
	copy: Copy;
	siteAddress: string;
} ) {
	const [ copied, setCopied ] = useState( false );
	return (
		<>
			<p className="text-[length:var(--text-sm)]">
				{ copy.diagnosticsHostStep }
			</p>
			<Button
				className="self-start"
				onClick={ () =>
					navigator.clipboard
						.writeText( hostMessage( check, copy, siteAddress ) )
						.then( () => setCopied( true ) )
				}
				size="sm"
				variant="outline"
			>
				<CopyIcon aria-hidden="true" data-icon="inline-start" />
				{ copied
					? copy.diagnosticsHostCopied
					: copy.diagnosticsHostCopy }
			</Button>
		</>
	);
}

function OtherChecks( {
	checks,
	copy,
}: {
	checks: DiagnosticsCheck[];
	copy: Copy;
} ) {
	return (
		<Collapsible>
			<CollapsibleTrigger
				className="group/row"
				render={ <Button size="sm" variant="ghost" /> }
			>
				{ copy.diagnosticsOtherChecks }
				<span className="text-muted-foreground">{ checks.length }</span>
				<ChevronDownIcon
					aria-hidden="true"
					className={ CHEVRON }
					data-icon="inline-end"
				/>
			</CollapsibleTrigger>
			<CollapsibleContent>
				<ul className="mt-1 divide-y divide-border">
					{ checks.map( ( check ) => (
						<OtherCheck
							check={ check }
							copy={ copy }
							key={ check.id }
						/>
					) ) }
				</ul>
			</CollapsibleContent>
		</Collapsible>
	);
}

function OtherCheck( {
	check,
	copy,
}: {
	check: DiagnosticsCheck;
	copy: Copy;
} ) {
	const passed = check.status === "ready";
	const Icon = passed ? CheckIcon : CircleDashedIcon;
	return (
		<li className="flex items-start gap-2.5 py-2.5">
			<Icon
				aria-hidden="true"
				className={ `mt-0.5 size-4 shrink-0 ${
					passed ? "text-[var(--success)]" : "text-muted-foreground"
				}` }
			/>
			<div className="grid min-w-0 flex-1 gap-0.5">
				<p className="text-[length:var(--text-sm)] font-medium">
					{ check.title }
				</p>
				<p className="text-[length:var(--text-xs)] text-muted-foreground">
					{ check.message }
				</p>
			</div>
			<span className="shrink-0 text-[length:var(--text-xs)] text-muted-foreground">
				{ passed ? copy.diagnosticsReady : copy.diagnosticsUnknown }
			</span>
		</li>
	);
}
