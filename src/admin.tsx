import * as React from "react";
import { Component, createRoot } from "@wordpress/element";
import type { ReactNode } from "react";
import { Alert, AlertDescription, AlertTitle } from "@morawp/ui/alert";
import { Button } from "@morawp/ui/button";
import { DirectionProvider } from "@morawp/ui/direction-provider";
import { App } from "./admin/app";
import { screenDirection } from "./admin/direction";
import type { Bootstrap } from "./admin/types";

const root = document.getElementById( "morawp-admin-root" );
const bootstrap = window.morawpPlugin;

// A render failure keeps the rest of wp-admin usable and offers a reload.
class ScreenErrorBoundary extends Component<
	{ copy: Bootstrap[ "copy" ]; children: ReactNode },
	{ failed: boolean }
> {
	state = { failed: false };

	static getDerivedStateFromError() {
		return { failed: true };
	}

	render() {
		if ( ! this.state.failed ) {
			return this.props.children;
		}
		const { copy } = this.props;
		return (
			<div className="morawp-app mx-auto max-w-[640px] py-8">
				<Alert variant="error">
					<AlertTitle>{ copy.screenErrorTitle }</AlertTitle>
					<AlertDescription>
						{ copy.screenErrorDescription }
					</AlertDescription>
					<Button
						className="mt-3"
						onClick={ () => window.location.reload() }
						size="sm"
						variant="outline"
					>
						{ copy.screenErrorReload }
					</Button>
				</Alert>
			</div>
		);
	}
}

if ( root && bootstrap ) {
	createRoot( root ).render(
		<DirectionProvider direction={ screenDirection() }>
			<ScreenErrorBoundary copy={ bootstrap.copy }>
				<App bootstrap={ bootstrap } />
			</ScreenErrorBoundary>
		</DirectionProvider>,
	);
}
