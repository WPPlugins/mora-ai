interface AjaxPostOptions {
	url: string;
	nonceField?: "nonce" | "_wpnonce";
	timeoutMs?: number;
	controller?: AbortController;
	parseHttpErrors?: boolean;
}

// parseHttpErrors also reads JSON from unsuccessful HTTP responses.
export async function ajaxPost(
	action: string,
	nonce: string,
	body: Record< string, string >,
	{
		url,
		nonceField = "nonce",
		timeoutMs,
		controller,
		parseHttpErrors = false,
	}: AjaxPostOptions,
) {
	const requestController =
		controller ??
		( timeoutMs === undefined ? undefined : new AbortController() );
	const timeout =
		timeoutMs === undefined
			? undefined
			: window.setTimeout( () => requestController?.abort(), timeoutMs );
	try {
		const response = await fetch( url, {
			method: "POST",
			credentials: "same-origin",
			headers: { "Content-Type": "application/x-www-form-urlencoded" },
			body: new URLSearchParams( {
				action,
				[ nonceField ]: nonce,
				...body,
			} ).toString(),
			signal: requestController?.signal,
		} );
		const payload =
			response.ok || parseHttpErrors ? await response.json() : null;
		return { ok: response.ok, payload };
	} finally {
		window.clearTimeout( timeout );
	}
}
