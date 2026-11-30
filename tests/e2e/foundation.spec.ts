import { expect, test } from '@playwright/test';

test('renders the Laravel React/Inertia starter in a real browser', async ({
    page,
}) => {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto('/');
    await expect(page.getByText("Let's get started")).toBeVisible();
    await expect(
        page.getByRole('link', { name: 'Documentation', exact: true }),
    ).toBeVisible();
    await expect(page).toHaveTitle(/Welcome/);
    expect(errors).toEqual([]);
});
