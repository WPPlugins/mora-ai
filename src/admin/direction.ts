import type {} from "./types";

// Dialogs render outside the screen root, so they read the screen's direction here.
export function screenDirection(): "ltr" | "rtl" {
	return window.morawpPlugin?.dir === "rtl" ? "rtl" : "ltr";
}
