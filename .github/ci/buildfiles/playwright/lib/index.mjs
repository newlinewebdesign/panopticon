import {defineConfig, devices, expect, test} from "@playwright/test";

export {devices, expect, test};

/** PHP failures printed into a page. Warnings and notices are the callers' own business. */
export const PHP_ERROR_PATTERN = /\b(?:Fatal error|Parse error|Catchable fatal error)\b:|\bUncaught (?:\w+\\)*\w*(?:Error|Exception)\b/;

export function defineAkeebaConfig({baseURL, use, ...config})
{
	return defineConfig({
		workers:       1,
		fullyParallel: false,
		forbidOnly:    true,
		...config,
		use: {baseURL, trace: "retain-on-failure", screenshot: "only-on-failure", ...use},
	});
}

/**
 * Collects JavaScript exceptions, console errors and failed requests. A document response is not a failed request:
 * the tests check the status of the pages they open. take() returns what was found so far and starts over.
 */
export function collectPageProblems(page)
{
	const problems = [];

	page.on("pageerror", (error) => problems.push(`pageerror: ${error.message}`));
	page.on("console", (message) =>
	{
		if (message.type() === "error")
		{
			problems.push(`console.error: ${message.text()}`);
		}
	});
	page.on("response", (response) =>
	{
		if (response.status() >= 400 && response.request().resourceType() !== "document")
		{
			problems.push(`HTTP ${response.status()}: ${response.url()}`);
		}
	});
	page.on("requestfailed", (request) =>
	{
		const reason = request.failure()?.errorText ?? "unknown";

		// The browser cancels pending requests when the page navigates away.
		if (reason !== "net::ERR_ABORTED")
		{
			problems.push(`requestfailed: ${request.url()} (${reason})`);
		}
	});

	return {take: () => problems.splice(0)};
}
