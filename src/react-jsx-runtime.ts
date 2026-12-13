import * as React from "react";
import type { ReactElement } from "react";

type ElementType = Parameters< typeof React.createElement >[ 0 ];
type ElementProps = Record< string, unknown > | null;

export const Fragment = React.Fragment;

export function jsx(
	type: ElementType,
	props: ElementProps,
	key?: React.Key,
): ReactElement {
	const keyedProps = key === undefined ? props : { ...props, key };
	return React.createElement( type, keyedProps );
}

export const jsxs = jsx;
export const jsxDEV = jsx;
