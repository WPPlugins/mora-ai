import * as React from "react";
import { useEffect, useState } from "@wordpress/element";

import { Alert, AlertTitle } from "@morawp/ui/alert";
import { Button } from "@morawp/ui/button";
import {
	CircleAlertIcon,
	CircleCheckIcon,
	InfoIcon,
	TriangleAlertIcon,
	XIcon,
} from "@morawp/ui/icons";
import {
	Toast,
	ToastClose,
	ToastContent,
	ToastPortal,
	ToastProvider,
	ToastTitle,
	ToastViewport,
	toast,
	useToastManager,
} from "@morawp/ui/toast";
import { ajaxPost } from "./ajax";
import type { PageNotice, Bootstrap } from "./types";

async function saveNoticeDismissal( notice: PageNotice, bootstrap: Bootstrap ) {
	try {
		const { payload } = await ajaxPost(
			"morawp_dismiss_admin_notice",
			bootstrap.actions.dismissNoticeNonce,
			{ fingerprint: notice.fingerprint, notice_id: notice.id },
			{ url: bootstrap.actions.ajaxUrl },
		);
		return payload?.success === true;
	} catch {
		return false;
	}
}

const NOTICE_ICON = {
	error: CircleAlertIcon,
	info: InfoIcon,
	success: CircleCheckIcon,
	warning: TriangleAlertIcon,
} as const;

// A plain confirmation of what the person just did is a toast on this page:
// it says so without pushing the page down. Problems stay in the page.
function isConfirmation( notice: PageNotice ) {
	return (
		"success" === notice.type &&
		notice.dismissible &&
		! notice.persist_dismissal &&
		! notice.action
	);
}

// Strict Mode runs effects twice; a confirmation is toasted once.
const toasted = new Set< string >();

function ToastList( { closeLabel }: { closeLabel: string } ) {
	const { toasts } = useToastManager();
	return toasts.map( ( item ) => (
		<Toast key={ item.id } toast={ item }>
			<ToastContent>
				<CircleCheckIcon
					aria-hidden="true"
					className="size-4 shrink-0 text-[var(--success)]"
				/>
				<ToastTitle className="min-w-0 flex-1" />
				<ToastClose aria-label={ closeLabel } />
			</ToastContent>
		</Toast>
	) );
}

// Where the page's toasts appear. The viewport carries the page's styles,
// since the portal draws it outside the page.
export function PageToaster( { bootstrap }: { bootstrap: Bootstrap } ) {
	return (
		<ToastProvider toastManager={ toast }>
			<ToastPortal>
				<ToastViewport className="morawp-app" dir={ bootstrap.dir }>
					<ToastList closeLabel={ bootstrap.copy.dismissNotice } />
				</ToastViewport>
			</ToastPortal>
		</ToastProvider>
	);
}

export function PageNotices( { bootstrap }: { bootstrap: Bootstrap } ) {
	const [ notices, setNotices ] = useState( () =>
		bootstrap.notices.filter( ( notice ) => ! isConfirmation( notice ) ),
	);

	useEffect( () => {
		bootstrap.notices.filter( isConfirmation ).forEach( ( notice ) => {
			const key = `${ notice.id }:${ notice.fingerprint }`;
			if ( toasted.has( key ) ) {
				return;
			}
			toasted.add( key );
			toast.add( {
				title: notice.detail || notice.message,
				type: "success",
			} );
		} );
	}, [ bootstrap.notices ] );

	useEffect( () => {
		const timers = bootstrap.notices
			// Only confirmations fade; a problem stays until the person dismisses it.
			.filter(
				( notice ) =>
					notice.dismissible &&
					! notice.persist_dismissal &&
					notice.type === "success",
			)
			.map( ( notice ) =>
				window.setTimeout( () => {
					setNotices( ( current ) =>
						current.filter( ( entry ) => entry.id !== notice.id ),
					);
				}, 10000 ),
			);
		return () =>
			timers.forEach( ( timer ) => window.clearTimeout( timer ) );
	}, [ bootstrap.notices ] );

	async function dismissNotice( notice: PageNotice ) {
		if (
			notice.persist_dismissal &&
			! ( await saveNoticeDismissal( notice, bootstrap ) )
		) {
			return;
		}
		setNotices( ( current ) =>
			current.filter( ( entry ) => entry.id !== notice.id ),
		);
	}

	if ( notices.length === 0 ) {
		return null;
	}

	return (
		<div className="grid gap-2" aria-live="polite">
			{ notices.map( ( notice ) => {
				const action = notice.action;
				const Icon = NOTICE_ICON[ notice.type ] ?? InfoIcon;
				return (
					<Alert
						key={ notice.id }
						className={ notice.dismissible ? "pe-11" : undefined }
						variant={ notice.type }
					>
						<Icon aria-hidden="true" />
						<div className="min-w-0">
							<AlertTitle>
								{ notice.detail || notice.message }
							</AlertTitle>
							{ action ? (
								<Button
									className="mt-2"
									onClick={ () =>
										window.location.assign( action.url )
									}
									size="sm"
									variant="outline"
								>
									{ action.label }
								</Button>
							) : null }
						</div>
						{ notice.dismissible ? (
							<button
								aria-label={ bootstrap.copy.dismissNotice }
								className="absolute end-3 top-1/2 -translate-y-1/2 grid size-7 place-items-center rounded-full text-muted-foreground hover:bg-muted hover:text-foreground"
								onClick={ () => void dismissNotice( notice ) }
								type="button"
							>
								<XIcon aria-hidden="true" className="size-4" />
							</button>
						) : null }
					</Alert>
				);
			} ) }
		</div>
	);
}
