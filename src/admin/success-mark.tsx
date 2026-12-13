import * as React from "react";

// The Dashboard's success mark: a dark disc whose check draws itself in
// (admin.css). It starts at the text's edge, with nothing around it.
export function SuccessMark() {
	return (
		<span
			aria-hidden="true"
			className="morawp-success-mark grid size-11 place-items-center rounded-full bg-foreground text-background"
		>
			<svg
				className="size-5"
				fill="none"
				stroke="currentColor"
				strokeLinecap="round"
				strokeLinejoin="round"
				strokeWidth="2.5"
				viewBox="0 0 24 24"
			>
				<path d="M5 12.5l4.5 4.5L19 7.5" />
			</svg>
		</span>
	);
}
