import { test, expect } from "./support/test";
import type { Locator, Page } from "@playwright/test";
import { mailRow, seed } from "./support/config";

/**
 * FORK (FORK.md 34): the reading pane's scrollbar floats over the mail.
 *
 * The pane's native scrollbar took its width out of the pane as soon as a
 * message was taller than it, so the message moved to the left and its frame
 * was laid out twice. Now the bar has no room of its own: a thumb is drawn
 * over the content while the pane scrolls and fades once it stops.
 *
 * Playwright hides scrollbars in headless Chromium; with them hidden the pane
 * never loses width and the first test proves nothing, so the flag comes off.
 *
 * ⚠ Run `php bin/console asset-map:compile` after changing assets/.
 */
test.use({ launchOptions: { ignoreDefaultArgs: ["--hide-scrollbars"] } });

/** Kept in sync with App\Command\Test\SeedRenderingCommand::SUBJECT_LONG. */
const SUBJECT = "E2E Long Body";

test.beforeEach(() => {
    seed("seed-mail", "seed-rendering");
});

const scroller = (page: Page): Locator => page.locator("[data-fork--overlay-scrollbar-target='scroller']").first();
const thumb = (page: Page): Locator => page.locator("[data-fork-overlay-thumb]").first();

async function openLongMessage(page: Page): Promise<void> {
    await page.goto("/mail/inbox");
    await mailRow(page, SUBJECT).click();
    await expect(scroller(page)).toBeVisible();
    // Taller than the pane, or there is nothing to scroll and no bar to speak of.
    await expect
        .poll(() => scroller(page).evaluate((element) => element.scrollHeight - element.clientHeight))
        .toBeGreaterThan(300);
}

test("the pane gives none of its width to a scrollbar", async ({ page }) => {
    await openLongMessage(page);

    const taken = await scroller(page).evaluate((element) => (element as HTMLElement).offsetWidth - element.clientWidth);

    expect(taken).toBe(0);
});

test("the thumb shows while the pane scrolls and fades after it stops", async ({ page }) => {
    await openLongMessage(page);

    await expect(thumb(page)).toHaveCSS("opacity", "0");

    await scroller(page).hover();
    await page.mouse.wheel(0, 240);

    await expect(thumb(page)).toHaveCSS("opacity", "1");
    expect(await scroller(page).evaluate((element) => element.scrollTop)).toBeGreaterThan(100);

    // 800 ms after the last scroll it starts to go, 600 ms later it is gone.
    await expect(thumb(page)).toHaveCSS("opacity", "0", { timeout: 4000 });
});

test("the thumb can be dragged", async ({ page }) => {
    await openLongMessage(page);

    await scroller(page).hover();
    await page.mouse.wheel(0, 40);
    await expect.poll(() => scroller(page).evaluate((element) => element.scrollTop)).toBeGreaterThan(0);

    // Onto the thumb at once, and only then wait for it to be fully shown.
    // The thumb takes the pointer for 800 ms after a scroll and needs 600 ms
    // of that to fade in, so "wait until opacity is 1, then move" left some
    // 100 ms to reach it: one more button in the message header was enough to
    // miss that, and the drag then selected text instead. A pointer resting on
    // the thumb keeps it shown, which is also what a hand does.
    const box = (await thumb(page).boundingBox())!;

    await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
    await expect(thumb(page)).toHaveCSS("opacity", "1");

    const before = await scroller(page).evaluate((element) => element.scrollTop);

    await page.mouse.down();
    await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2 + 80, { steps: 4 });
    await page.mouse.up();

    expect(await scroller(page).evaluate((element) => element.scrollTop)).toBeGreaterThan(before + 100);
});
