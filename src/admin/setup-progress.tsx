import * as React from "react";
import { useState } from "@wordpress/element";
import type { ReactNode } from "react";

import { CheckIcon, Loader2Icon, TriangleAlertIcon } from "@morawp/ui/icons";
import { cn } from "@morawp/ui/utils";
import type { SetupStep, Bootstrap } from "./types";

export function setupStalled( bootstrap: Bootstrap ) {
	return "attention" === bootstrap.setup?.phase;
}

const SETUP_STEPS: Array< [ SetupStep, string ] > = [
	[ "connected", "setupStepConnected" ],
	[ "details", "setupStepDetails" ],
	[ "reachable", "setupStepReachable" ],
];

// The setup's steps: a tick once done, a spinner on the one running now.
export function SetupSteps( { bootstrap }: { bootstrap: Bootstrap } ) {
	const setup = bootstrap.setup;
	if ( ! setup ) {
		return null;
	}
	const stalled = "attention" === setup.phase;
	const current = stalled
		? setup.stalledStep
		: SETUP_STEPS.find( ( [ step ] ) => ! setup.done[ step ] )?.[ 0 ];
	return (
		<ol className="m-0 grid w-full max-w-[360px] list-none gap-3 p-0 text-start">
			{ SETUP_STEPS.map( ( [ step, label ] ) => {
				const done = setup.done[ step ];
				const running = ! done && step === current;
				return (
					<li
						aria-current={ running ? "step" : undefined }
						className="flex items-center gap-3 text-[length:var(--text-sm)]"
						key={ step }
					>
						<SwapOnChange
							value={ done ? "done" : String( running ) }
						>
							<SetupMark
								done={ done }
								running={ running }
								stalled={ stalled }
							/>
						</SwapOnChange>
						<span
							className={
								done || running
									? "text-foreground"
									: "text-muted-foreground"
							}
						>
							{ done ? (
								<span className="sr-only">
									{ bootstrap.copy.setupDone }{ " " }
								</span>
							) : null }
							{ bootstrap.copy[ label ] }
						</span>
					</li>
				);
			} ) }
		</ol>
	);
}

// A soft swap when the value changes, never on first render (page load).
function SwapOnChange( {
	children,
	value,
}: {
	children: ReactNode;
	value: string;
} ) {
	const [ first ] = useState( value );
	return (
		<span
			className={ cn(
				"grid shrink-0 place-items-center",
				value !== first && "morawp-step-swap",
			) }
			key={ value }
		>
			{ children }
		</span>
	);
}

function SetupMark( {
	done,
	running,
	stalled,
}: {
	done: boolean;
	running: boolean;
	stalled: boolean;
} ) {
	if ( done ) {
		return (
			<span
				aria-hidden="true"
				className="grid size-5 shrink-0 place-items-center rounded-full bg-[var(--morawp-orange)] text-white"
			>
				<CheckIcon className="size-3" />
			</span>
		);
	}
	if ( running ) {
		return stalled ? (
			<TriangleAlertIcon
				aria-hidden="true"
				className="size-5 shrink-0 text-[var(--warning)]"
			/>
		) : (
			<Loader2Icon
				aria-hidden="true"
				className="size-5 shrink-0 animate-spin text-[var(--morawp-orange)] motion-reduce:animate-none"
			/>
		);
	}
	return (
		<span
			aria-hidden="true"
			className="size-5 shrink-0 rounded-full border-[1.5px] border-border"
		/>
	);
}
