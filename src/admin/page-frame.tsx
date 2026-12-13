import * as React from "react";
import { useState } from "@wordpress/element";

import { buttonVariants } from "@morawp/ui/button";
import {
	DropdownMenu,
	DropdownMenuContent,
	DropdownMenuGroup,
	DropdownMenuItem,
	DropdownMenuSeparator,
	DropdownMenuTrigger,
} from "@morawp/ui/dropdown-menu";
import {
	BookOpenIcon,
	ChevronDownIcon,
	ChevronsUpDownIcon,
	MessageIcon,
	WrenchIcon,
} from "@morawp/ui/icons";
import { cn } from "@morawp/ui/utils";
import { ConnectionDiagnostics } from "../connection-diagnostics";
import { screenDirection } from "./direction";
import type { Bootstrap } from "./types";

// The Dashboard's ten Workspace hues, in Gateway's picture-number order
// (morawp-dashboard/lib/workspace-icons.ts). None is orange: that is the mark's.
const WORKSPACE_HUES = [
	"#3b82f6",
	"#8b5cf6",
	"#ec4899",
	"#ef4444",
	"#d97706",
	"#65a30d",
	"#059669",
	"#0891b2",
	"#a855f7",
	"#64748b",
];

// The name's first letter or number as one character, as the Dashboard draws it.
function workspaceInitial( name: string ) {
	for ( const character of Array.from( name.trim() ) ) {
		if ( /[\p{L}\p{N}]/u.test( character ) ) {
			const upper = character.toUpperCase();
			return Array.from( upper ).length === 1 ? upper : character;
		}
	}
	return "W";
}

// The Workspace's picture as the Dashboard draws it: its letter on its own hue,
// sized by the tile's height. A Gateway that has not sent the hue yet gets a
// neutral tile rather than a guessed colour.
export function WorkspaceTile( {
	bootstrap,
	className,
}: {
	bootstrap: Bootstrap;
	className: string;
} ) {
	// wp_localize_script hands numbers over as strings.
	const hue = WORKSPACE_HUES[ Number( bootstrap.workspaceIcon ) - 1 ];
	return (
		<span
			aria-hidden="true"
			className={ cn(
				"grid shrink-0 place-items-center overflow-hidden rounded-[var(--radius-control)] font-semibold leading-none",
				hue ? "" : "bg-[var(--inset)] text-[color:var(--ink-2)]",
				className,
			) }
			style={ {
				containerType: "size",
				...( hue
					? {
							background: `color-mix(in srgb, ${ hue } 22%, var(--card))`,
							color: `color-mix(in srgb, ${ hue } 60%, var(--foreground))`,
					  }
					: {} ),
			} }
		>
			<span style={ { fontSize: "55cqh" } }>
				{ workspaceInitial( bootstrap.workspaceName ) }
			</span>
		</span>
	);
}

const menuAlign = () => ( "rtl" === screenDirection() ? "start" : "end" );

// A menu row that opens a MoraWP page in a new tab; the label names the link.
function MenuLink( {
	href,
	icon: LinkIcon,
	label,
}: {
	href: string;
	icon: typeof BookOpenIcon;
	label: string;
} ) {
	return (
		<DropdownMenuItem
			render={
				<a
					aria-label={ label }
					href={ href }
					rel="noopener noreferrer"
					target="_blank"
				/>
			}
		>
			<LinkIcon aria-hidden="true" />
			{ label }
		</DropdownMenuItem>
	);
}

// Documentation, troubleshooting and support.
function HelpRows( {
	bootstrap,
	onTroubleshoot,
}: {
	bootstrap: Bootstrap;
	onTroubleshoot: () => void;
} ) {
	const { copy, links } = bootstrap;
	return (
		<>
			<DropdownMenuGroup>
				<MenuLink
					href={ links.documentation }
					icon={ BookOpenIcon }
					label={ copy.documentation }
				/>
				<DropdownMenuItem onClick={ onTroubleshoot }>
					<WrenchIcon aria-hidden="true" />
					{ copy.troubleshootShort }
				</DropdownMenuItem>
				<MenuLink
					href={ links.support }
					icon={ MessageIcon }
					label={ copy.contactSupport }
				/>
			</DropdownMenuGroup>
		</>
	);
}

// Before a Workspace is attached, help is the only thing the header offers.
function HelpMenu( {
	bootstrap,
	onTroubleshoot,
}: {
	bootstrap: Bootstrap;
	onTroubleshoot: () => void;
} ) {
	return (
		<DropdownMenu>
			<DropdownMenuTrigger
				render={
					<button
						className={ cn(
							buttonVariants( { variant: "ghost" } ),
							"gap-1",
						) }
						type="button"
					/>
				}
			>
				{ bootstrap.copy.help }
				<ChevronDownIcon
					aria-hidden="true"
					className="size-3 shrink-0"
				/>
			</DropdownMenuTrigger>
			<DropdownMenuContent
				align={ menuAlign() }
				className="morawp-app morawp-floating-surface"
				dir={ screenDirection() }
			>
				<HelpRows
					bootstrap={ bootstrap }
					onTroubleshoot={ onTroubleshoot }
				/>
			</DropdownMenuContent>
		</DropdownMenu>
	);
}

// The one menu of a connected website, opened from its Workspace: help, then
// what can be changed on this website, the destructive change last.
function WorkspaceMenu( {
	bootstrap,
	onTroubleshoot,
	websiteItems,
}: {
	bootstrap: Bootstrap;
	onTroubleshoot: () => void;
	websiteItems?: React.ReactNode;
} ) {
	return (
		<DropdownMenu>
			<DropdownMenuTrigger
				render={
					<button
						className={ cn(
							buttonVariants( { variant: "ghost" } ),
							"h-10 max-w-64 gap-2.5 rounded-full px-2",
						) }
						type="button"
					/>
				}
			>
				<WorkspaceTile bootstrap={ bootstrap } className="size-7" />
				<span className="min-w-0 truncate text-[14px] font-semibold text-foreground">
					{ bootstrap.workspaceName }
				</span>
				<ChevronsUpDownIcon
					aria-hidden="true"
					className="size-4 shrink-0 text-muted-foreground"
				/>
			</DropdownMenuTrigger>
			<DropdownMenuContent
				align={ menuAlign() }
				className="morawp-app morawp-floating-surface"
				dir={ screenDirection() }
			>
				{ /* Opens like the Dashboard's profile menu: the picture, the name
					and what it is, over a hairline. */ }
				<div className="mb-1 flex min-w-0 items-center gap-2.5 border-b border-[var(--line-soft)] px-2.5 pb-[11px] pt-2.5">
					<WorkspaceTile bootstrap={ bootstrap } className="size-8" />
					<span className="min-w-0">
						<span className="block truncate text-[length:var(--text-sm)] font-medium text-foreground">
							{ bootstrap.workspaceName }
						</span>
						<span className="mt-0.5 block truncate text-[length:var(--text-xs)] text-muted-foreground">
							{ bootstrap.copy.workspaceLabel }
						</span>
					</span>
				</div>
				<HelpRows
					bootstrap={ bootstrap }
					onTroubleshoot={ onTroubleshoot }
				/>
				{ websiteItems ? (
					<>
						<DropdownMenuSeparator />
						<DropdownMenuGroup>{ websiteItems }</DropdownMenuGroup>
					</>
				) : null }
			</DropdownMenuContent>
		</DropdownMenu>
	);
}

// The page's top line: the mark, then one menu. Once connected it is the
// Workspace's; before that it is help.
export function PageHeader( {
	bootstrap,
	connected,
	websiteItems,
}: {
	bootstrap: Bootstrap;
	connected: boolean;
	websiteItems?: React.ReactNode;
} ) {
	const [ troubleshootOpen, setTroubleshootOpen ] = useState( false );
	const openTroubleshoot = () => setTroubleshootOpen( true );
	return (
		<header className="flex min-h-16 flex-wrap items-center justify-between gap-3 border-b border-border px-6 py-3 sm:px-10">
			<img
				alt="MoraWP"
				className="h-6 w-auto"
				height="24"
				src={ bootstrap.assets.logo }
				width="115"
			/>
			<nav aria-label={ bootstrap.copy.pluginLinks }>
				{ connected ? (
					<WorkspaceMenu
						bootstrap={ bootstrap }
						onTroubleshoot={ openTroubleshoot }
						websiteItems={ websiteItems }
					/>
				) : (
					<HelpMenu
						bootstrap={ bootstrap }
						onTroubleshoot={ openTroubleshoot }
					/>
				) }
			</nav>
			<ConnectionDiagnostics
				actions={ bootstrap.actions }
				connected={ bootstrap.connected }
				copy={ bootstrap.copy }
				onOpenChange={ setTroubleshootOpen }
				open={ troubleshootOpen }
				report={ bootstrap.diagnostics }
			/>
		</header>
	);
}
