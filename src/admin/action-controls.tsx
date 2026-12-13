import * as React from "react";
import { useEffect, useState } from "@wordpress/element";
import type { FormEvent, ReactNode } from "react";

import { Button, buttonVariants } from "@morawp/ui/button";
import { cn } from "@morawp/ui/utils";
import { fetchPendingState } from "./status-hooks";
import type { Bootstrap } from "./types";

// Long enough to read the note and to absorb an accidental second click.
const NEW_TAB_NOTE_MS = 4000;

interface ActionFormProps {
	actionName: string;
	bootstrap: Bootstrap;
	children: ReactNode;
	disabled?: boolean;
	newTab?: boolean;
	/** After a new-tab submit, reload this page once the request exists. */
	reloadWhenStarted?: boolean;
	nonce: string;
	size?: "default" | "sm";
	variant?: "default" | "ghost" | "outline" | "warning";
}

// The approval tab stores the request before it leaves for MoraWP, usually
// within a second or two. Each check reads Gateway (20 reads a minute), so
// this page asks at most 10 times, then gives the button back.
const START_CHECK_INTERVAL_MS = 3000;
const START_CHECK_LIMIT = 10;

async function reloadWhenRequestStarts( bootstrap: Bootstrap ) {
	for ( let attempt = 0; attempt < START_CHECK_LIMIT; attempt++ ) {
		await new Promise( ( resolve ) =>
			window.setTimeout( resolve, START_CHECK_INTERVAL_MS ),
		);
		const result = await fetchPendingState( bootstrap );
		if (
			result &&
			! [ "none", "expired", "held" ].includes( result.state )
		) {
			window.location.reload();
			return;
		}
	}
}

export function ActionForm( {
	actionName,
	bootstrap,
	children,
	disabled = false,
	newTab = false,
	reloadWhenStarted = false,
	nonce,
	size = "default",
	variant = "default",
}: ActionFormProps ) {
	const [ loading, setLoading ] = useState( false );
	const [ openedInNewTab, setOpenedInNewTab ] = useState( false );

	useEffect( () => {
		if ( ! openedInNewTab ) {
			return;
		}
		const timer = window.setTimeout(
			() => setOpenedInNewTab( false ),
			NEW_TAB_NOTE_MS,
		);
		return () => window.clearTimeout( timer );
	}, [ openedInNewTab ] );

	function handleSubmit( event: FormEvent< HTMLFormElement > ) {
		if ( disabled ) {
			event.preventDefault();
			return;
		}

		if ( ! newTab ) {
			setLoading( true );
			return;
		}
		setOpenedInNewTab( true );
		if ( reloadWhenStarted ) {
			// Stays busy so a second click cannot start a second request.
			setLoading( true );
			void reloadWhenRequestStarts( bootstrap ).finally( () =>
				setLoading( false ),
			);
		}
	}

	return (
		<form
			action={ bootstrap.actions.url }
			method="post"
			onSubmit={ handleSubmit }
			target={ newTab ? "_blank" : undefined }
			className="grid justify-items-center gap-1.5"
		>
			<input name="action" type="hidden" value={ actionName } />
			<input name="_wpnonce" type="hidden" value={ nonce } />
			<Button
				disabled={ disabled || openedInNewTab }
				loading={ loading }
				size={ size }
				type="submit"
				variant={ variant }
			>
				{ children }
			</Button>
			{ openedInNewTab ? (
				<p
					className="m-0 text-[length:var(--text-sm)] text-muted-foreground"
					role="status"
				>
					{ bootstrap.copy.openedInNewTab }
				</p>
			) : null }
		</form>
	);
}

export function ExternalButton( {
	children,
	href,
	variant = "outline",
}: {
	children: ReactNode;
	href: string;
	variant?: "default" | "outline" | "ghost";
} ) {
	return (
		<a
			className={ cn( buttonVariants( { variant } ), "gap-1.5" ) }
			href={ href }
			rel="noopener noreferrer"
			target="_blank"
		>
			{ children }
		</a>
	);
}
