import * as React from "react";
import { useState } from "@wordpress/element";

import { Button } from "@morawp/ui/button";
import {
	Dialog,
	DialogContent,
	DialogDescription,
	DialogTitle,
} from "@morawp/ui/dialog";
import { cn } from "@morawp/ui/utils";
import { screenDirection } from "./direction";
import { AgentChat, AgentStack, ApprovalWindow, SceneStage } from "./scenes";
import { siteAddress } from "./stage";
import type { Bootstrap } from "./types";

// Remembered by this browser only: the tour is a greeting, not a setting.
const SEEN_KEY = "morawp-welcome-tour-seen";

function readSeen() {
	try {
		return "1" === window.localStorage.getItem( SEEN_KEY );
	} catch {
		// With storage switched off it cannot stay closed, so it stays away.
		return true;
	}
}

function writeSeen() {
	try {
		window.localStorage.setItem( SEEN_KEY, "1" );
	} catch {
		// Nothing to remember it in.
	}
}

// Opens once, on the first visit to a website that has not started connecting.
export function useWelcomeTour( firstVisit: boolean ) {
	const [ open, setOpen ] = useState( () => firstVisit && ! readSeen() );
	const close = () => {
		writeSeen();
		setOpen( false );
	};
	return { open, close };
}

function Progress( { count, step }: { count: number; step: number } ) {
	return (
		<span aria-hidden="true" className="flex gap-1.5">
			{ Array.from( { length: count }, ( _, index ) => (
				<span
					className={ cn(
						"h-1 flex-1 rounded-full transition-colors duration-(--duration-medium) ease-(--ease-smooth-out) motion-reduce:transition-none",
						index <= step
							? "bg-[var(--morawp-orange)]"
							: "bg-border",
					) }
					key={ index }
				/>
			) ) }
		</span>
	);
}

// The page's full-size pictures, shrunk to fit the dialog's short stage.
function TourPicture( { children }: { children: React.ReactNode } ) {
	return (
		<div className="grid w-[440px] origin-center scale-[0.6] place-items-center">
			{ children }
		</div>
	);
}

export function WelcomeTour( {
	bootstrap,
	onClose,
	open,
}: {
	bootstrap: Bootstrap;
	onClose: () => void;
	open: boolean;
} ) {
	const { copy } = bootstrap;
	const [ step, setStep ] = useState( 0 );
	const steps = [
		{
			title: copy.tourStep1Title,
			body: copy.tourStep1Body,
			scene: (
				<TourPicture>
					<AgentChat
						address={ siteAddress( bootstrap ) }
						copy={ copy }
					/>
				</TourPicture>
			),
		},
		{
			title: copy.tourStep2Title,
			body: copy.tourStep2Body,
			scene: (
				<TourPicture>
					<ApprovalWindow
						address={ siteAddress( bootstrap ) }
						copy={ copy }
						state="open"
					/>
				</TourPicture>
			),
		},
		{
			title: copy.tourStep3Title,
			body: copy.tourStep3Body,
			scene: <AgentStack />,
		},
	];
	const last = step === steps.length - 1;
	const current = steps[ step ];

	return (
		<Dialog
			onOpenChange={ ( next ) => ( next ? undefined : onClose() ) }
			open={ open }
		>
			<DialogContent
				className="morawp-app morawp-tour-surface"
				dir={ screenDirection() }
				// Skip and Escape close it; a corner X would sit on the picture.
				showCloseButton={ false }
			>
				<SceneStage className="h-64">
					<div
						className="morawp-step-swap grid w-full place-items-center"
						key={ step }
					>
						{ current.scene }
					</div>
				</SceneStage>
				<div className="grid gap-5 px-7 pb-6 pt-6">
					<Progress count={ steps.length } step={ step } />
					<div className="morawp-step-swap grid gap-2" key={ step }>
						<DialogTitle className="text-[length:var(--text-xl)] font-medium leading-snug">
							{ current.title }
						</DialogTitle>
						<DialogDescription className="text-[length:var(--text-base)] leading-relaxed">
							{ current.body }
						</DialogDescription>
					</div>
					<div className="flex items-center justify-between gap-3 pt-1">
						{ last ? (
							<span />
						) : (
							<button
								className="text-[length:var(--text-sm)] text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
								onClick={ onClose }
								type="button"
							>
								{ copy.tourSkip }
							</button>
						) }
						<div className="flex items-center gap-2">
							{ 0 === step ? null : (
								<Button
									onClick={ () => setStep( step - 1 ) }
									variant="outline"
								>
									{ copy.tourBack }
								</Button>
							) }
							<Button
								onClick={ () =>
									last ? onClose() : setStep( step + 1 )
								}
							>
								{ last ? copy.tourDone : copy.tourNext }
							</Button>
						</div>
					</div>
				</div>
			</DialogContent>
		</Dialog>
	);
}
