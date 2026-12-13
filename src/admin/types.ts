import type { DiagnosticsReport } from "../connection-diagnostics";

type Tone = "success" | "warning";

export type SetupStep = "connected" | "details" | "reachable";

interface PluginSetup {
	phase: "setting_up" | "ready" | "attention";
	done: Record< SetupStep, boolean >;
	stalledStep: SetupStep | null;
	failureReason: string | null;
	startedAt: string;
}

export interface PageNotice {
	action?: { label: string; url: string };
	dismissible: boolean;
	fingerprint: string;
	id: string;
	message: string;
	/** A failure's reason, shown alone in place of `message`. */
	detail?: string;
	persist_dismissal: boolean;
	type: "error" | "info" | "success" | "warning";
}

export type AgentAccessBlock = "workspace" | "website";

export type SetupRecovery = "redeliver" | "retry" | "uncertain" | null;

interface PendingConnection {
	canReopen: boolean;
	/** Set while the waiting request came from a setup link. */
	setupMode?: boolean;
	setupFailed?: boolean;
	setupFailureMessage?: string;
	/** Which attempt this is, so a page notices another tab replaced it. */
	attemptId?: string;
	/** The local attempt number Cancel must name. */
	attemptSeq?: number;
	/** A newer local start replaced this request before Gateway saw it. */
	stale?: boolean;
	tokenRef?: string;
	setupRecovery?: SetupRecovery;
	/** Saved by /start, but MoraWP has not acknowledged the approval yet. */
	setupApprovalPending?: boolean;
	canRetry?: boolean;
	nonces?: { retry: string };
	// The request was consumed and its callback handshake is still running.
	completing: boolean;
	held?: boolean;
	expiresAt: string | null;
}

export interface AgentSecrets {
	shown: boolean;
	shownAt: string;
	shownBy: string;
}

// "callback_failed": approved in MoraWP, but the handshake with this website failed.
type PendingState =
	| "waiting"
	| "callback_failed"
	| "finishing"
	| "held"
	| "expired";

/** Where a setup link's request stands after approval. */
export interface SetupProgress {
	approvalPending: boolean;
	canRetry: boolean;
	recovery: SetupRecovery;
	/** Set once MoraWP ended the setup without connecting; nothing to retry. */
	failureMessage: string | null;
}

export interface SetupLinkPreview {
	requestedUrl: string;
	workspaceName: string;
	agentName: string | null;
	source: string;
	createdAt: string;
	expiresAt: string;
}

/** A setup link from an AI app or MoraWP, waiting for an admin here. */
export interface SetupLink {
	// "blocked_by_pending": a standard request is waiting; it goes first.
	state:
		| "preview"
		| "invalid"
		| "mismatch"
		| "error"
		| "unsupported"
		| "blocked_by_pending";
	tokenRef: string;
	message: string;
	preview?: SetupLinkPreview;
	/**
	 * The connection policy Connect agrees to; null when this edition's setup
	 * approval carries none.
	 */
	policy?: { version: string; text: string } | null;
	nonces: {
		connect: string;
		decline: string;
		/** Forgets the link here only; MoraWP is not told. */
		dismiss: string;
	};
}

/** A key Gateway staged; only an administrator's click here activates it. */
export interface ConnectionOffer {
	nonce: string;
	workspace: string;
	expiresAt?: string | null;
	confirmationStarted?: boolean;
	attemptId?: string;
}

export interface ConnectionResolution {
	activate?: ConnectionOffer;
	restore?: ConnectionOffer;
}

export interface Bootstrap {
	connectionResolution: ConnectionResolution | null;
	actions: {
		setupIntakeNonce: string;
		agentSecretsNonce: string;
		ajaxUrl: string;
		autoSyncNonce: string;
		cancelNonce: string;
		openApprovalNonce: string;
		disconnectNonce: string;
		dismissNoticeNonce: string;
		diagnosticsNonce: string;
		pendingStatusNonce: string;
		reconnectNonce: string;
		startNonce: string;
		syncNonce: string;
		url: string;
	};
	assets: { logo: string };
	accountAvatarUrl: string;
	accountName: string;
	agentAccessBlock: "" | AgentAccessBlock;
	agentSecrets: AgentSecrets;
	copyDecisionPending: boolean;
	identityReconnectNonce: string;
	blockers: Array< { message: string; title: string } >;
	canStartConnection: boolean;
	connected: boolean;
	copy: Record< string, string >;
	diagnostics: DiagnosticsReport;
	links: {
		dashboard: string;
		documentation: string;
		siteDashboard: string;
		support: string;
	};
	needsReconnect: boolean;
	runtimeSecretUnavailable: boolean;
	// Changed security keys are fixed by disconnecting; other causes are not.
	runtimeSecretKeysChanged: boolean;
	runtimeSecretMessage: string;
	notices: PageNotice[];
	pendingConnection: PendingConnection | null;
	pendingExpired: boolean;
	lastHeardAt: string;
	locale: string;
	/** Direction of the language MoraWP's own sentences are shown in. */
	dir: "ltr" | "rtl";
	refreshNotice?: PageNotice;
	siteAddress: string;
	status: { label: string; tone: Tone };
	/** Gateway's first setup of this connection; null from older Gateways. */
	setup?: PluginSetup | null;
	setupLink?: SetupLink | null;
	setupFailureMessage?: string;
	verificationMessage: string;
	verificationPending: boolean;
	// Client only: the follow-up checks ran out while Gateway still reported one pending.
	verificationStalled?: boolean;
	// Client only: the first setup's automatic checks ran out.
	setupGaveUp?: boolean;
	workspaceName: string;
	/** The Workspace colour preset, 1–10; wp_localize_script sends it as a string. */
	workspaceIcon: number | string;
}

declare global {
	interface Window {
		morawpPlugin?: Bootstrap;
	}
}

export type { PendingState };
