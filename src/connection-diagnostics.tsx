import * as React from "react";
import { useEffect, useRef, useState } from "@wordpress/element";
import { screenDirection } from "./admin/direction";
import {
	DiagnosticsResult,
	problemsIn,
	type DiagnosticsCheck,
} from "./admin/diagnostics-result";
import { Alert, AlertTitle } from "@morawp/ui/alert";
import { Button } from "@morawp/ui/button";
import {
	Dialog,
	DialogContent,
	DialogDescription,
	DialogFooter,
	DialogHeader,
	DialogTitle,
	DialogTrigger,
} from "@morawp/ui/dialog";
import { CopyIcon, RefreshCwIcon } from "@morawp/ui/icons";
import { Spinner } from "@morawp/ui/spinner";
import { ajaxPost } from "./admin/ajax";

// Matches the server's cooldown between network checks.
const RUN_COOLDOWN_MS = 30000;

export interface DiagnosticsReport {
	version: string;
	wordpressVersion: string;
	checkedAt: string;
	blockingCount: number;
	// What support needs to find the website; absent from older reports.
	site?: {
		address: string;
		siteId: string;
		pluginInstanceId: string;
		connectedAt: string;
		php: string;
		server: string;
	};
	checks: DiagnosticsCheck[];
}

interface Props {
	report: DiagnosticsReport;
	actions: {
		ajaxUrl: string;
		diagnosticsNonce: string;
		url: string;
		reconnectNonce: string;
	};
	copy: Record< string, string >;
	connected: boolean;
	// Opened from elsewhere (the Help menu) instead of its own button.
	open?: boolean;
	onOpenChange?: ( open: boolean ) => void;
}

function isReport( value: unknown ): value is DiagnosticsReport {
	if ( ! value || typeof value !== "object" ) {
		return false;
	}
	const data = value as Partial< DiagnosticsReport >;
	return (
		typeof data.version === "string" &&
		typeof data.wordpressVersion === "string" &&
		typeof data.checkedAt === "string" &&
		typeof data.blockingCount === "number" &&
		Array.isArray( data.checks ) &&
		data.checks.length <= 20 &&
		data.checks.every(
			( check ) =>
				check &&
				typeof check === "object" &&
				[ "ready", "blocked", "warning", "unknown" ].includes(
					check.status,
				) &&
				[
					check.id,
					check.title,
					check.message,
					check.next,
					check.repair,
				].every( ( field ) => typeof field === "string" ) &&
				[ undefined, true, false ].includes( check.forHost ),
		)
	);
}

async function requestReport(
	actions: Props[ "actions" ],
	action: string,
	nonce: string,
	body: Record< string, string >,
	fallback: string,
) {
	try {
		const { ok, payload } = await ajaxPost( action, nonce, body, {
			url: actions.ajaxUrl,
			timeoutMs: 15000,
			parseHttpErrors: true,
		} );
		if ( ! ok || payload?.success !== true || ! isReport( payload.data ) ) {
			throw new Error(
				typeof payload?.data?.message === "string"
					? payload.data.message
					: fallback,
			);
		}
		return payload.data;
	} catch ( error ) {
		if (
			error instanceof Error &&
			error.name !== "AbortError" &&
			error.name !== "SyntaxError" &&
			error.name !== "TypeError"
		) {
			throw error;
		}
		throw new Error( fallback );
	}
}

export function ConnectionDiagnostics( {
	report: initialReport,
	actions,
	copy,
	connected,
	open,
	onOpenChange,
}: Props ) {
	const titleRef = useRef< HTMLHeadingElement >( null );
	const [ report, setReport ] = useState( initialReport );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( "" );
	const [ copied, setCopied ] = useState( false );
	const [ ownOpen, setOwnOpen ] = useState( false );
	const lastRunAt = useRef( 0 );
	const isOpen = open ?? ownOpen;
	const setOpen = onOpenChange ?? setOwnOpen;
	// The page load only has the local checks; the first run adds the network ones.
	const checking = busy && 0 === lastRunAt.current;
	// Running the checks again only helps after fixing something they found.
	const hasProblems = problemsIn( report.checks ).length > 0;

	async function run() {
		setBusy( true );
		setError( "" );
		setCopied( false );
		try {
			setReport(
				await requestReport(
					actions,
					"morawp_connection_diagnostics",
					actions.diagnosticsNonce,
					{},
					copy.diagnosticsFailed,
				),
			);
		} catch ( failure ) {
			setError(
				failure instanceof Error
					? failure.message
					: copy.diagnosticsFailed,
			);
		} finally {
			lastRunAt.current = Date.now();
			setBusy( false );
		}
	}

	// Opening runs the checks; within the server's 30-second cooldown the last result stays.
	useEffect( () => {
		if ( isOpen && Date.now() - lastRunAt.current > RUN_COOLDOWN_MS ) {
			run();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- run on opening only.
	}, [ isOpen ] );

	function renderRepair( check: DiagnosticsCheck ) {
		if ( check.repair !== "reconnect" || ! connected ) {
			return null;
		}
		return (
			<form action={ actions.url } className="self-start" method="post">
				<input name="action" type="hidden" value="morawp_reconnect" />
				<input
					name="_wpnonce"
					type="hidden"
					value={ actions.reconnectNonce }
				/>
				<Button disabled={ busy } size="sm" type="submit">
					{ copy.reconnect }
				</Button>
			</form>
		);
	}

	async function copyReport() {
		try {
			await navigator.clipboard.writeText(
				JSON.stringify( report, null, 2 ),
			);
			setCopied( true );
		} catch {
			setError( copy.reportCopyFailed );
		}
	}

	return (
		<Dialog onOpenChange={ setOpen } open={ isOpen }>
			{ undefined === open ? (
				<DialogTrigger
					render={ <Button variant="outline" /> }
				>
					{ copy.troubleshoot }
				</DialogTrigger>
			) : null }
			<DialogContent
				className="morawp-app morawp-diagnostics-surface"
				closeLabel={ copy.close }
				dir={ screenDirection() }
				initialFocus={ titleRef }
				size="wide"
			>
				<DialogHeader className="pb-2">
					<DialogTitle
						render={ <h2 ref={ titleRef } tabIndex={ -1 } /> }
					>
						{ copy.troubleshoot }
					</DialogTitle>
					<DialogDescription>
						{ copy.diagnosticsDescription }
					</DialogDescription>
				</DialogHeader>
				<div className="morawp-diagnostics-body grid gap-3">
					{ error ? (
						<Alert variant="error">
							<AlertTitle>{ error }</AlertTitle>
						</Alert>
					) : null }
					{ checking ? (
						<p className="flex items-center gap-2 text-[length:var(--text-sm)] text-muted-foreground">
							<Spinner aria-hidden="true" />
							{ copy.diagnosticsChecking }
						</p>
					) : (
						<DiagnosticsResult
							checks={ report.checks }
							copy={ copy }
							renderRepair={ renderRepair }
							siteAddress={ report.site?.address ?? "" }
						/>
					) }
					{ copied ? (
						<p className="text-[length:var(--text-xs)] text-muted-foreground">
							{ copy.reportPrivacy }
						</p>
					) : null }
				</div>
				<DialogFooter className="sm:justify-between">
					<Button
						disabled={ busy }
						onClick={ copyReport }
						size="sm"
						variant="ghost"
					>
						<CopyIcon aria-hidden="true" />
						{ copied ? copy.reportCopied : copy.copyReport }
					</Button>
					{ hasProblems || error ? (
						<Button loading={ busy } onClick={ run } size="sm">
							<RefreshCwIcon aria-hidden="true" />
							{ copy.runDiagnostics }
						</Button>
					) : null }
				</DialogFooter>
			</DialogContent>
		</Dialog>
	);
}
