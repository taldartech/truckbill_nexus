import { expect, test } from '@playwright/test';

test.describe('application footer', () => {
    test('login footer shows branding, policy links, contact modal, copyright and version', async ({
        page,
    }) => {
        await page.goto('/login');

        const footer = page.getByTestId('app-footer');
        await expect(footer).toBeVisible();
        await expect(
            footer.getByText('TruckBill', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            footer.getByRole('link', { name: 'Fleetezee Private Limited' }),
        ).toBeVisible();

        const privacy = footer.getByRole('link', { name: 'Privacy Policy' });
        await expect(privacy).toHaveAttribute(
            'href',
            'https://www.truckbill.in/policies/privacy-policy.html',
        );
        await expect(privacy).toHaveAttribute('target', '_blank');

        const terms = footer.getByRole('link', { name: 'Terms & Conditions' });
        await expect(terms).toHaveAttribute(
            'href',
            'https://www.truckbill.in/policies/terms-and-conditions.html',
        );

        const year = new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Asia/Kolkata',
            year: 'numeric',
        }).format(new Date());
        await expect(
            footer.getByText(`© ${year} TruckBill. All rights reserved.`),
        ).toBeVisible();
        await expect(footer.getByTitle('Application Version')).toHaveText(
            /^v\d+\.\d+\.\d+/,
        );

        const footerBox = await footer.boundingBox();
        const viewport = page.viewportSize();
        expect(footerBox).not.toBeNull();
        expect(viewport).not.toBeNull();
        expect(
            (footerBox?.y ?? 0) + (footerBox?.height ?? 0),
        ).toBeGreaterThanOrEqual((viewport?.height ?? 0) - 2);

        await expect(
            footer.getByRole('link', { name: 'Help & Support' }),
        ).toHaveCount(0);

        await footer.getByRole('button', { name: 'Contact Us' }).click();
        const contact = page.getByTestId('contact-us-dialog');
        await expect(contact).toBeVisible();
        await expect(contact.getByText('Contact Us')).toBeVisible();
        await expect(
            contact.getByRole('link', {
                name: 'support@truckbill.in',
                exact: true,
            }),
        ).toBeVisible();
        await expect(
            contact.getByRole('link', { name: '+91 97844 51256' }),
        ).toBeVisible();
        await expect(
            contact.getByRole('link', { name: '+91 97849 46004' }),
        ).toBeVisible();
        await expect(
            contact.getByText('Mon – Sat: 10:00 AM – 7:00 PM IST'),
        ).toBeVisible();
        await expect(
            contact.getByRole('link', { name: 'Fleetezee Private Limited' }),
        ).toBeVisible();
        await expect(
            contact.getByRole('button', { name: 'Close' }),
        ).toHaveCount(1);
        await contact.getByRole('button', { name: 'Close' }).click();
        await expect(contact).toBeHidden();
    });

    test('footer stacks cleanly on a mobile viewport', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/login');

        const footer = page.getByTestId('app-footer');
        await expect(footer).toBeVisible();
        await expect(
            footer.getByRole('link', { name: 'Help & Support' }),
        ).toHaveCount(0);
        await expect(
            footer.getByRole('link', { name: 'Privacy Policy' }),
        ).toBeVisible();
        await expect(
            footer.getByRole('button', { name: 'Contact Us' }),
        ).toBeVisible();
        await expect(footer.getByTitle('Application Version')).toBeVisible();

        const footerBox = await footer.boundingBox();
        expect(footerBox).not.toBeNull();
        expect(
            (footerBox?.y ?? 0) + (footerBox?.height ?? 0),
        ).toBeGreaterThanOrEqual(842);

        const overflow = await page.evaluate(() => {
            const root = document.documentElement;

            return root.scrollWidth - root.clientWidth;
        });
        expect(overflow).toBeLessThanOrEqual(2);

        const privacyBox = await footer
            .getByRole('link', { name: 'Privacy Policy' })
            .boundingBox();
        const termsBox = await footer
            .getByRole('link', { name: 'Terms & Conditions' })
            .boundingBox();
        const contactBox = await footer
            .getByRole('button', { name: 'Contact Us' })
            .boundingBox();
        expect(privacyBox).not.toBeNull();
        expect(termsBox).not.toBeNull();
        expect(contactBox).not.toBeNull();
        expect(
            Math.abs((privacyBox?.y ?? 0) - (termsBox?.y ?? 0)),
        ).toBeLessThanOrEqual(2);
        expect(
            Math.abs((privacyBox?.y ?? 0) - (contactBox?.y ?? 0)),
        ).toBeLessThanOrEqual(2);
    });

    test('footer uses one row when branding, links and version fit', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1600, height: 900 });
        await page.goto('/login');

        const footer = page.getByTestId('app-footer');
        await expect(footer).toHaveAttribute('data-layout', 'single');

        const linksBox = await footer
            .getByTestId('app-footer-links')
            .boundingBox();
        const brandingBox = await footer
            .getByTestId('app-footer-branding')
            .boundingBox();
        const metaBox = await footer
            .getByTestId('app-footer-meta')
            .boundingBox();
        expect(linksBox).not.toBeNull();
        expect(brandingBox).not.toBeNull();
        expect(metaBox).not.toBeNull();
        expect(
            Math.abs((brandingBox?.y ?? 0) - (linksBox?.y ?? 0)),
        ).toBeLessThanOrEqual(4);
        expect(
            Math.abs((brandingBox?.y ?? 0) - (metaBox?.y ?? 0)),
        ).toBeLessThanOrEqual(4);
    });

    test('footer uses two rows when only branding and version fit together', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 720, height: 800 });
        await page.goto('/login');

        const footer = page.getByTestId('app-footer');
        await expect(footer).toHaveAttribute('data-layout', 'double');

        const linksBox = await footer
            .getByRole('link', { name: 'Privacy Policy' })
            .boundingBox();
        const brandingBox = await footer
            .getByTestId('app-footer-branding')
            .boundingBox();
        const metaBox = await footer
            .getByTestId('app-footer-meta')
            .boundingBox();
        expect(linksBox).not.toBeNull();
        expect(brandingBox).not.toBeNull();
        expect(metaBox).not.toBeNull();
        expect(linksBox?.y ?? 0).toBeLessThan(brandingBox?.y ?? 0);
        expect(
            Math.abs((brandingBox?.y ?? 0) - (metaBox?.y ?? 0)),
        ).toBeLessThanOrEqual(4);
        expect(linksBox?.height ?? 0).toBeLessThanOrEqual(20);
        expect(brandingBox?.height ?? 0).toBeLessThanOrEqual(22);
    });

    test('footer uses three rows when branding and version cannot share a row', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/login');

        const footer = page.getByTestId('app-footer');
        await expect(footer).toHaveAttribute('data-layout', 'triple');

        const linksBox = await footer
            .getByTestId('app-footer-links')
            .boundingBox();
        const brandingBox = await footer
            .getByTestId('app-footer-branding')
            .boundingBox();
        const metaBox = await footer
            .getByTestId('app-footer-meta')
            .boundingBox();
        expect(linksBox).not.toBeNull();
        expect(brandingBox).not.toBeNull();
        expect(metaBox).not.toBeNull();
        expect(linksBox?.y ?? 0).toBeLessThan(brandingBox?.y ?? 0);
        expect(brandingBox?.y ?? 0).toBeLessThan(metaBox?.y ?? 0);
    });
});
