import * as React from "react";
import type { ReactNode } from "react";

import { BrandMark } from "@morawp/ui/brand";
import {
	ArrowUpIcon,
	CheckIcon,
	ChevronsUpDownIcon,
	ClockIcon,
	KeyRoundIcon,
	Loader2Icon,
	PlusIcon,
} from "@morawp/ui/icons";
import {
	StepDescription,
	StepItem,
	StepList,
	StepNumber,
	StepTitle,
} from "@morawp/ui/step-list";
import { cn } from "@morawp/ui/utils";
import { WordPressLogo } from "@morawp/ui/wordpress-logo";

// Pictures of the real screens around this one: the AI app an owner talks to
// and MoraWP's approval page. They copy those screens, so they are drawn here
// rather than shipped as images, and agents are named as their makers write them.

export type AgentApp = "claude" | "chatgpt" | "cursor" | "gemini" | "other";

const AGENT_NAMES: Record< Exclude< AgentApp, "other" >, string > = {
	claude: "Claude",
	chatgpt: "ChatGPT",
	cursor: "Cursor",
	gemini: "Gemini",
};

/**
 * The app a setup link names, when its logo is one this page carries.
 *
 * @param name The AI app name the link gave.
 */
export function agentApp( name: string ): AgentApp {
	const lower = name.toLowerCase();
	const found = ( Object.keys( AGENT_NAMES ) as AgentApp[] ).find( ( app ) =>
		lower.includes( app ),
	);
	return found ?? "other";
}

// Each maker's mark, as the Dashboard shows it.
export function AgentLogo( {
	app,
	className,
}: {
	app: AgentApp;
	className?: string;
} ) {
	const props = {
		"aria-hidden": true,
		className: cn( "shrink-0", className ),
		focusable: false,
		xmlns: "http://www.w3.org/2000/svg",
	} as const;
	switch ( app ) {
		case "claude":
			return (
				<svg { ...props } fill="#D97757" viewBox="0 0 100 100">
					<path d="m19.6 66.5 19.7-11 .3-1-.3-.5h-1l-3.3-.2-11.2-.3L14 53l-9.5-.5-2.4-.5L0 49l.2-1.5 2-1.3 2.9.2 6.3.5 9.5.6 6.9.4L38 49.1h1.6l.2-.7-.5-.4-.4-.4L29 41l-10.6-7-5.6-4.1-3-2-1.5-2-.6-4.2 2.7-3 3.7.3.9.2 3.7 2.9 8 6.1L37 36l1.5 1.2.6-.4.1-.3-.7-1.1L33 25l-6-10.4-2.7-4.3-.7-2.6c-.3-1-.4-2-.4-3l3-4.2L28 0l4.2.6L33.8 2l2.6 6 4.1 9.3L47 29.9l2 3.8 1 3.4.3 1h.7v-.5l.5-7.2 1-8.7 1-11.2.3-3.2 1.6-3.8 3-2L61 2.6l2 2.9-.3 1.8-1.1 7.7L59 27.1l-1.5 8.2h.9l1-1.1 4.1-5.4 6.9-8.6 3-3.5L77 13l2.3-1.8h4.3l3.1 4.7-1.4 4.9-4.4 5.6-3.7 4.7-5.3 7.1-3.2 5.7.3.4h.7l12-2.6 6.4-1.1 7.6-1.3 3.5 1.6.4 1.6-1.4 3.4-8.2 2-9.6 2-14.3 3.3-.2.1.2.3 6.4.6 2.8.2h6.8l12.6 1 3.3 2 1.9 2.7-.3 2-5.1 2.6-6.8-1.6-16-3.8-5.4-1.3h-.8v.4l4.6 4.5 8.3 7.5L89 80.1l.5 2.4-1.3 2-1.4-.2-9.2-7-3.6-3-8-6.8h-.5v.7l1.8 2.7 9.8 14.7.5 4.5-.7 1.4-2.6 1-2.7-.6-5.8-8-6-9-4.7-8.2-.5.4-2.9 30.2-1.3 1.5-3 1.2-2.5-2-1.4-3 1.4-6.2 1.6-8 1.3-6.4 1.2-7.9.7-2.6v-.2H49L43 72l-9 12.3-7.2 7.6-1.7.7-3-1.5.3-2.8L24 86l10-12.8 6-7.9 4-4.6-.1-.5h-.3L17.2 77.4l-4.7.6-2-2 .2-3 1-1 8-5.5Z" />
				</svg>
			);
		case "chatgpt":
			return (
				<svg
					{ ...props }
					fill="currentColor"
					viewBox="118.557 119.958 484.139 479.818"
				>
					<path d="M304.246 294.611V249.028C304.246 245.189 305.687 242.309 309.044 240.392L400.692 187.612C413.167 180.415 428.042 177.058 443.394 177.058C500.971 177.058 537.44 221.682 537.44 269.182C537.44 272.54 537.44 276.379 536.959 280.218L441.954 224.558C436.197 221.201 430.437 221.201 424.68 224.558L304.246 294.611ZM518.245 472.145V363.224C518.245 356.505 515.364 351.707 509.608 348.349L389.174 278.296L428.519 255.743C431.877 253.826 434.757 253.826 438.115 255.743L529.762 308.523C556.154 323.879 573.905 356.505 573.905 388.171C573.905 424.636 552.315 458.225 518.245 472.141V472.145ZM275.937 376.182L236.592 353.152C233.235 351.235 231.794 348.354 231.794 344.515V238.956C231.794 187.617 271.139 148.749 324.4 148.749C344.555 148.749 363.264 155.468 379.102 167.463L284.578 222.164C278.822 225.521 275.942 230.319 275.942 237.039V376.186L275.937 376.182ZM360.626 425.122L304.246 393.455V326.283L360.626 294.616L417.002 326.283V393.455L360.626 425.122ZM396.852 570.989C376.698 570.989 357.989 564.27 342.151 552.276L436.674 497.574C442.431 494.217 445.311 489.419 445.311 482.699V343.552L485.138 366.582C488.495 368.499 489.936 371.379 489.936 375.219V480.778C489.936 532.117 450.109 570.985 396.852 570.985V570.989ZM283.134 463.99L191.486 411.211C165.094 395.854 147.343 363.229 147.343 331.562C147.343 294.616 169.415 261.509 203.48 247.593V356.991C203.48 363.71 206.361 368.508 212.117 371.866L332.074 441.437L292.729 463.99C289.372 465.907 286.491 465.907 283.134 463.99ZM277.859 542.68C223.639 542.68 183.813 501.895 183.813 451.514C183.813 447.675 184.294 443.836 184.771 439.997L279.295 494.698C285.051 498.056 290.812 498.056 296.568 494.698L417.002 425.127V470.71C417.002 474.549 415.562 477.429 412.204 479.346L320.557 532.126C308.081 539.323 293.206 542.68 277.854 542.68H277.859ZM396.852 599.776C454.911 599.776 503.37 558.513 514.41 503.812C568.149 489.896 602.696 439.515 602.696 388.176C602.696 354.587 588.303 321.962 562.392 298.45C564.791 288.373 566.231 278.296 566.231 268.224C566.231 199.611 510.571 148.267 446.274 148.267C433.322 148.267 420.846 150.184 408.37 154.505C386.775 133.392 357.026 119.958 324.4 119.958C266.342 119.958 217.883 161.22 206.843 215.921C153.104 229.837 118.557 280.218 118.557 331.557C118.557 365.146 132.95 397.771 158.861 421.283C156.462 431.36 155.022 441.437 155.022 451.51C155.022 520.123 210.682 571.466 274.978 571.466C287.931 571.466 300.407 569.549 312.883 565.228C334.473 586.341 364.222 599.776 396.852 599.776Z" />
				</svg>
			);
		case "cursor":
			return (
				<svg
					{ ...props }
					fill="currentColor"
					fillRule="evenodd"
					viewBox="0 0 24 24"
				>
					<path d="M22.106 5.68L12.5.135a.998.998 0 00-.998 0L1.893 5.68a.84.84 0 00-.419.726v11.186c0 .3.16.577.42.727l9.607 5.547a.999.999 0 00.998 0l9.608-5.547a.84.84 0 00.42-.727V6.407a.84.84 0 00-.42-.726zm-.603 1.176L12.228 22.92c-.063.108-.228.064-.228-.061V12.34a.59.59 0 00-.295-.51l-9.11-5.26c-.107-.062-.063-.228.062-.228h18.55c.264 0 .428.286.296.514z" />
				</svg>
			);
		case "gemini":
			return (
				<svg { ...props } viewBox="0 0 24 24">
					<path
						d="M20.616 10.835a14.147 14.147 0 01-4.45-3.001 14.111 14.111 0 01-3.678-6.452.503.503 0 00-.975 0 14.134 14.134 0 01-3.679 6.452 14.155 14.155 0 01-4.45 3.001c-.65.28-1.318.505-2.002.678a.502.502 0 000 .975c.684.172 1.35.397 2.002.677a14.147 14.147 0 014.45 3.001 14.112 14.112 0 013.679 6.453.502.502 0 00.975 0c.172-.685.397-1.351.677-2.003a14.145 14.145 0 013.001-4.45 14.113 14.113 0 016.453-3.678.503.503 0 000-.975 13.245 13.245 0 01-2.003-.678z"
						fill="#3186FF"
					/>
				</svg>
			);
		default:
			return <BrandMark aria-hidden height={ 12 } />;
	}
}

const LOGO_TILE =
	"grid place-items-center rounded-full border border-border bg-card ring-4 ring-background";

// The agents MoraWP connects, overlapping like the Dashboard's agent stack.
export function AgentStack() {
	const apps: AgentApp[] = [ "claude", "chatgpt", "cursor", "gemini" ];
	return (
		<span aria-hidden="true" className="flex w-fit items-center" dir="ltr">
			{ apps.map( ( app, index ) => (
				<span
					className={ cn(
						LOGO_TILE,
						"size-11 text-foreground",
						index > 0 && "-ms-2.5",
					) }
					key={ app }
					style={ { zIndex: apps.length - index } }
				>
					<AgentLogo app={ app } className="size-5" />
				</span>
			) ) }
		</span>
	);
}

export interface MarkBadge {
	icon: React.ComponentType< { className?: string } >;
	spin?: boolean;
	tone: string;
}

// MoraWP over this website, as on the Dashboard's approval page; a small
// badge on the website's corner says where the connection stands.
export function ConnectionMark( {
	badge,
	size = "lg",
}: {
	badge?: MarkBadge;
	size?: "lg" | "sm";
} ) {
	const tile = "lg" === size ? "size-11" : "size-9";
	const BadgeIcon = badge?.icon;
	return (
		<span aria-hidden="true" className="flex w-fit items-center" dir="ltr">
			<span className={ cn( LOGO_TILE, tile, "relative z-10" ) }>
				<BrandMark aria-hidden height={ "lg" === size ? 15 : 12 } />
			</span>
			<span className={ cn( LOGO_TILE, tile, "relative -ms-2.5" ) }>
				<WordPressLogo
					className={ "lg" === size ? "size-6" : "size-5" }
				/>
				{ badge && BadgeIcon ? (
					<span
						className="absolute -bottom-1 -end-1 grid size-5 place-items-center rounded-full text-white ring-2 ring-background"
						style={ { background: badge.tone } }
					>
						<BadgeIcon
							className={ cn(
								"size-3",
								badge.spin &&
									"animate-spin motion-reduce:animate-none",
							) }
						/>
					</span>
				) : null }
			</span>
		</span>
	);
}

// One beat of the chat: it comes in after the beats before it.
function Beat( { children, step }: { children: ReactNode; step: number } ) {
	return (
		<div
			data-chat-step=""
			style={ { "--chat-step": step } as React.CSSProperties }
		>
			{ children }
		</div>
	);
}

// Claude's own colours, as claude.ai draws them; any other app takes the
// screen's tokens.
const CLAUDE_CHAT = {
	"--chat-accent": "#D97757",
	"--chat-accent-ink": "#FFFFFF",
	"--chat-bubble": "#F0EEE6",
	"--chat-field": "#FFFFFF",
	"--chat-ink": "#141413",
	"--chat-ink-2": "#3D3D3A",
	"--chat-line": "#E8E6DC",
	"--chat-muted": "#8A8780",
	"--chat-page": "#FAF9F5",
	"--chat-panel": "rgb(255 255 255 / 0.6)",
};
const PLAIN_CHAT = {
	"--chat-accent": "var(--foreground)",
	"--chat-accent-ink": "var(--background)",
	"--chat-bubble": "var(--muted)",
	"--chat-field": "var(--card)",
	"--chat-ink": "var(--foreground)",
	"--chat-ink-2": "var(--ink-2)",
	"--chat-line": "var(--border)",
	"--chat-muted": "var(--muted-foreground)",
	"--chat-page": "var(--card)",
	"--chat-panel": "rgb(255 255 255 / 0.6)",
};

// A tool call the way the AI app lists it: MoraWP's mark, what it did, where.
function ToolCall( {
	address,
	children,
	step,
}: {
	address: string;
	children: string;
	step: number;
} ) {
	return (
		<Beat step={ step }>
			<div className="flex items-center gap-2.5 px-3 py-2">
				<span className="grid size-6 shrink-0 place-items-center rounded-md border border-[color:var(--chat-line)] bg-[var(--chat-field)]">
					<BrandMark aria-hidden height={ 9 } />
				</span>
				<span className="min-w-0 flex-1 truncate text-[12.5px] text-[var(--chat-ink-2)]">
					{ children }
				</span>
				<span
					className="hidden truncate text-[11px] text-[var(--chat-muted)] sm:inline"
					dir="ltr"
				>
					{ address }
				</span>
				<CheckIcon className="morawp-chat-check size-3.5 shrink-0 text-[var(--success)]" />
			</div>
		</Beat>
	);
}

export interface ChatTurn {
	answer: string;
	ask: string;
	tools: string[];
}

// The AI app with MoraWP connected: the owner's request, MoraWP's tool calls
// on this website, the answer and the composer. Claude gets its own colours,
// type and spark; other apps a plain window under their name. It plays once
// as the page opens (admin.css), so it reads as work happening.
export function ChatWindow( {
	address,
	app,
	appName,
	reply,
	turn,
}: {
	address: string;
	app: AgentApp;
	appName: string;
	/** The composer's placeholder, already naming the app. */
	reply: string;
	turn: ChatTurn;
} ) {
	const claude = "claude" === app;
	const style = {
		...( claude ? CLAUDE_CHAT : PLAIN_CHAT ),
		background: "var(--chat-page)",
	} as React.CSSProperties;
	return (
		<div
			className="morawp-chat-play w-full max-w-[440px] overflow-hidden rounded-[16px] border border-[color:var(--chat-line)] text-start shadow-[0_1px_2px_rgb(0_0_0/0.04),0_12px_32px_-12px_rgb(0_0_0/0.16)]"
			style={ style }
		>
			<div className="flex items-center gap-2 border-b border-[color:var(--chat-line)] px-4 py-2.5">
				<span className="grid size-5 place-items-center text-foreground">
					<AgentLogo app={ app } className="size-4" />
				</span>
				<span className="text-[13px] font-medium text-[var(--chat-ink)]">
					{ appName }
				</span>
			</div>
			<div className="grid gap-4 px-4 pb-4 pt-5">
				<Beat step={ 0 }>
					<div className="flex justify-end">
						<p className="m-0 max-w-[82%] rounded-[14px] px-3.5 py-2.5 text-[13px] leading-[1.45] text-[var(--chat-ink)] bg-[var(--chat-bubble)]">
							{ turn.ask }
						</p>
					</div>
				</Beat>
				<div className="overflow-hidden rounded-[12px] border border-[color:var(--chat-line)] bg-[var(--chat-panel)] divide-y divide-[color:var(--chat-line)]">
					{ turn.tools.map( ( tool, index ) => (
						<ToolCall
							address={ address }
							key={ tool }
							step={ 1 + index }
						>
							{ tool }
						</ToolCall>
					) ) }
				</div>
				<Beat step={ 1 + turn.tools.length }>
					<p
						className={ cn(
							"m-0 text-[14px] leading-[1.55] text-[var(--chat-ink)]",
							claude && "font-serif rtl:[font-family:inherit]",
						) }
					>
						{ turn.answer }
					</p>
					{ claude ? (
						<AgentLogo app="claude" className="mt-3 size-5" />
					) : null }
				</Beat>
				<div className="rounded-[16px] border border-[color:var(--chat-line)] bg-[var(--chat-field)] px-3.5 pb-2.5 pt-3 shadow-[0_1px_2px_rgb(0_0_0/0.04)]">
					<p className="m-0 truncate text-[13px] text-[var(--chat-muted)]">
						{ reply }
					</p>
					<div className="mt-3 flex items-center justify-between">
						<span className="grid size-7 place-items-center rounded-lg border border-[color:var(--chat-line)] text-[var(--chat-ink-2)]">
							<PlusIcon className="size-3.5" />
						</span>
						<span className="flex items-center gap-2.5">
							{ claude ? (
								<span className="text-[12px] text-[var(--chat-ink-2)]">
									Sonnet 5.5
								</span>
							) : null }
							<span className="grid size-7 place-items-center rounded-lg bg-[var(--chat-accent)] text-[var(--chat-accent-ink)]">
								<ArrowUpIcon className="size-3.5" />
							</span>
						</span>
					</div>
				</div>
			</div>
		</div>
	);
}

// Claude editing this website through MoraWP: what the owner gets once connected.
// The request and its steps are an example, written in the page's language.
export function AgentChat( {
	address,
	copy,
}: {
	address: string;
	copy: Record< string, string >;
} ) {
	return (
		<ChatWindow
			address={ address }
			app="claude"
			appName={ AGENT_NAMES.claude }
			reply={ copy.previewReply.replace( "%s", AGENT_NAMES.claude ) }
			turn={ {
				answer: copy.previewDone,
				ask: copy.previewAsk,
				tools: [ copy.previewRead, copy.previewEdit ],
			} }
		/>
	);
}

// The AI app that sent a setup link, asked to connect this website.
export function SetupLinkChat( {
	address,
	appName,
	copy,
}: {
	address: string;
	appName: string;
	copy: Record< string, string >;
} ) {
	return (
		<ChatWindow
			address={ address }
			app={ agentApp( appName ) }
			appName={ appName }
			reply={ copy.previewReply.replace( "%s", appName ) }
			turn={ {
				answer: copy.previewConnectDone,
				ask: copy.previewConnectAsk.replace( "%s", address ),
				tools: [ copy.previewConnectTool ],
			} }
		/>
	);
}

// A browser window around a page of app.morawp.com.
function BrowserFrame( { children }: { children: ReactNode } ) {
	return (
		<div className="w-full max-w-[440px] overflow-hidden rounded-[16px] border border-border bg-card text-start shadow-[0_1px_2px_rgb(0_0_0/0.04),0_12px_32px_-12px_rgb(0_0_0/0.16)]">
			<div className="flex items-center gap-3 border-b border-border px-3.5 py-2.5">
				<span className="flex gap-1.5" dir="ltr">
					<span className="size-2.5 rounded-full bg-[#e4e4e4]" />
					<span className="size-2.5 rounded-full bg-[#e4e4e4]" />
					<span className="size-2.5 rounded-full bg-[#e4e4e4]" />
				</span>
				<span
					className="flex-1 truncate rounded-md bg-[var(--inset)] px-2.5 py-1 text-center text-[11px] text-muted-foreground"
					dir="ltr"
				>
					app.morawp.com
				</span>
				<span className="w-[42px]" />
			</div>
			<div className="bg-[var(--inset)] px-6 py-7">{ children }</div>
		</div>
	);
}

export type ApprovalState = "open" | "finishing" | "expired";

// MoraWP's approval page for this website, in the Dashboard's own words: the
// website, the Workspace it joins, Cancel and Connect website, and the key
// line under the card. Finishing shows Connect working; an expired request
// shows the page MoraWP shows then.
export function ApprovalWindow( {
	address,
	copy,
	state,
}: {
	address: string;
	copy: Record< string, string >;
	state: ApprovalState;
} ) {
	if ( "expired" === state ) {
		return (
			<BrowserFrame>
				<div className="grid justify-items-center gap-3 text-center">
					<ConnectionMark
						badge={ {
							icon: ClockIcon,
							tone: "var(--muted-foreground)",
						} }
						size="sm"
					/>
					<p className="m-0 text-[15px] font-semibold text-foreground">
						{ copy.sceneExpiredTitle }
					</p>
					<p className="m-0 max-w-[300px] text-[12.5px] leading-[1.5] text-muted-foreground">
						{ copy.sceneExpiredBody }
					</p>
				</div>
			</BrowserFrame>
		);
	}
	const finishing = "finishing" === state;
	return (
		<BrowserFrame>
			<div className="grid justify-items-center gap-3">
				<ConnectionMark size="sm" />
				<p className="m-0 text-[15px] font-semibold text-foreground">
					{ copy.sceneApproveTitle }
				</p>
			</div>
			<div className="mt-4 overflow-hidden rounded-[14px] border border-border bg-card">
				<div className="flex items-center gap-2.5 px-4 py-3.5">
					<span className="grid size-8 shrink-0 place-items-center rounded-[10px] bg-[var(--inset)]">
						<WordPressLogo className="size-4" />
					</span>
					<span
						className="truncate text-[13px] font-medium text-foreground"
						dir="ltr"
					>
						{ address }
					</span>
				</div>
				<div className="flex items-center justify-between gap-3 border-t border-border px-4 py-2.5 text-[12px]">
					<span className="text-muted-foreground">
						{ copy.workspaceLabel }
					</span>
					<span className="flex items-center gap-1.5 text-foreground">
						{ copy.sceneYourWorkspace }
						<ChevronsUpDownIcon className="size-3 text-muted-foreground" />
					</span>
				</div>
				<div className="grid grid-cols-2 gap-2 border-t border-border p-3">
					<span className="grid h-8 place-items-center rounded-full bg-[var(--inset)] text-[12px] font-medium text-foreground">
						{ copy.cancel }
					</span>
					<span
						className={ cn(
							"flex h-8 items-center justify-center gap-1.5 rounded-full bg-foreground text-[12px] font-medium text-background",
							finishing && "opacity-70",
						) }
					>
						{ finishing ? (
							<Loader2Icon className="size-3 animate-spin motion-reduce:animate-none" />
						) : null }
						{ finishing
							? copy.sceneConnecting
							: copy.sceneConnectWebsite }
					</span>
				</div>
			</div>
			<p className="m-0 mt-3 text-center text-[11px] leading-[1.5] text-muted-foreground">
				<KeyRoundIcon className="me-1 inline size-3 align-[-2px]" />
				{ copy.sceneKeyNote }
			</p>
		</BrowserFrame>
	);
}

// The Dashboard's setup while it waits for this website.
export function WaitingWindow( {
	address,
	copy,
}: {
	address: string;
	copy: Record< string, string >;
} ) {
	return (
		<BrowserFrame>
			<div className="grid justify-items-center gap-3 text-center">
				<ConnectionMark size="sm" />
				<p className="m-0 text-[15px] font-semibold text-foreground">
					{ copy.sceneWaiting }
				</p>
				<p className="m-0 flex items-center gap-2 rounded-full border border-border bg-card px-3 py-1.5 text-[12px] text-foreground">
					<Loader2Icon className="size-3.5 animate-spin text-muted-foreground motion-reduce:animate-none" />
					<span dir="ltr">{ address }</span>
				</p>
			</div>
		</BrowserFrame>
	);
}

export interface FixStep {
	description?: string;
	title: string;
}

// What to do, in order, with the action that checks it last. It is the
// content of the page, so it shows on every screen size.
export function FixPanel( {
	action,
	steps,
	title,
}: {
	action?: ReactNode;
	steps: FixStep[];
	title: string;
} ) {
	return (
		<div className="grid gap-5 rounded-[var(--radius-card)] border border-border bg-card p-6 text-start shadow-[var(--shadow-card)]">
			<p className="m-0 text-[length:var(--text-sm)] font-medium text-muted-foreground">
				{ title }
			</p>
			<StepList className="m-0 list-none p-0">
				{ steps.map( ( step, index ) => (
					<StepItem key={ step.title }>
						<StepNumber>{ index + 1 }</StepNumber>
						<span className="min-w-0">
							<StepTitle className="text-[length:var(--text-sm)]">
								{ step.title }
							</StepTitle>
							{ step.description ? (
								<StepDescription>
									{ step.description }
								</StepDescription>
							) : null }
						</span>
					</StepItem>
				) ) }
			</StepList>
			{ action ? (
				<div className="flex flex-wrap items-center gap-3 border-t border-border pt-5">
					{ action }
				</div>
			) : null }
		</div>
	);
}

// The plain stage a picture stands on.
export function SceneStage( {
	children,
	className,
}: {
	children: ReactNode;
	className?: string;
} ) {
	return (
		<div
			aria-hidden="true"
			className={ cn(
				"grid place-items-center overflow-hidden bg-[var(--inset)] px-8",
				className,
			) }
		>
			{ children }
		</div>
	);
}
