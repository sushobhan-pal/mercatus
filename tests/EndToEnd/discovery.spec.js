/**
 * Discovery, end to end (core.catalog §8, TEST-1 Layer 7).
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { watchPolicy } = require( './csp' );

test.describe( 'Discovery', () => {
	test( 'an administrator maps an attribute to a category; a vendor fills it with a value of their own and publishes; a buyer searches the catalog, filters by the category and the value, and finds the product', async ( {
		browser,
		page,
		requestUtils,
	} ) => {
		const run = Date.now();
		const categoryName = `Shirts ${ run }`;
		const attributeName = `Fabric ${ run }`;
		const valueName = `Hemp ${ run }`;
		const productName = `Hemp shirt ${ run }`;
		const storeName = `Hemp House ${ run }`;
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/product_cat',
			data: { name: categoryName },
		} );

		// The administrator adds the attribute and requires it in the category.
		const adminViolations = watchPolicy( page );
		const admin = page.getByRole( 'main' );
		await page.goto( '/dashboard/' );
		await page
			.getByRole( 'navigation', { name: 'Dashboard' } )
			.getByRole( 'link', { name: 'Attributes', exact: true } )
			.click();
		await admin.getByLabel( 'Name', { exact: true } ).fill( attributeName );
		await admin.getByRole( 'button', { name: 'Add attribute' } ).click();
		await expect( admin.getByText( 'Saved.' ) ).toBeVisible();
		await admin.getByLabel( categoryName ).click();
		await admin.getByLabel( 'Add an attribute' ).fill( attributeName );
		await page.getByRole( 'option', { name: attributeName } ).click();
		await admin.getByLabel( `${ attributeName } is required` ).check();
		const [ saved ] = await Promise.all( [
			// api-fetch sends a PUT as a POST that names it.
			page.waitForResponse(
				( response ) =>
					response.request().method() !== 'GET' &&
					/\/mercatus\/v1\/categories\/\d+\/attributes/.test(
						decodeURIComponent( response.url() )
					)
			),
			admin
				.getByRole( 'button', {
					name: 'Save the category’s attributes',
				} )
				.click(),
		] );
		expect( saved.ok() ).toBe( true );
		await expect(
			admin.getByLabel( `${ attributeName } is required` )
		).toBeChecked();

		// A visitor applies, is approved and opens their store.
		const vendorContext = await browser.newContext( {
			storageState: { cookies: [], origins: [] },
		} );
		const vendor = await vendorContext.newPage();
		const vendorViolations = watchPolicy( vendor );
		const main = vendor.getByRole( 'main' );
		const menu = vendor.getByRole( 'navigation', { name: 'Dashboard' } );
		await vendor.goto( '/dashboard/' );
		await vendor.getByLabel( 'Email' ).fill( `hemp-${ run }@example.com` );
		await vendor.getByLabel( 'Password' ).fill( `Test-${ run }-password` );
		await vendor.getByLabel( 'Store name' ).fill( storeName );
		await vendor.getByRole( 'button', { name: 'Apply to sell' } ).click();
		await expect(
			main.getByText( 'We’re reviewing your application.' )
		).toBeVisible();
		const queue = await requestUtils.rest( {
			path: '/mercatus/v1/vendor-applications',
			params: { status: 'pending', per_page: 100 },
		} );
		const application = queue.items.find(
			( item ) => item.store_name === storeName
		);
		await requestUtils.rest( {
			method: 'POST',
			path: `/mercatus/v1/vendor-applications/${ application.id }/approve`,
		} );
		await vendor.reload();
		await menu.getByRole( 'link', { name: 'Store', exact: true } ).click();
		await main.getByLabel( 'Store is open' ).check();
		await main.getByRole( 'button', { name: 'Save store' } ).click();
		await expect( main.getByText( 'Store saved.' ) ).toBeVisible();

		// They create a product in the category, give it a fabric of their own, and publish it.
		await menu
			.getByRole( 'link', { name: 'Products', exact: true } )
			.click();
		await main.getByRole( 'link', { name: 'Add product' } ).click();
		await main.getByLabel( 'Name', { exact: true } ).fill( productName );
		await main.getByLabel( 'Regular price' ).fill( '24' );
		await main.getByLabel( categoryName ).check();
		const fabric = main.getByLabel( `${ attributeName } (required)` );
		await fabric.fill( valueName );
		await fabric.press( 'Enter' );
		await main.getByRole( 'button', { name: 'Create draft' } ).click();
		await main.getByRole( 'button', { name: 'Publish' } ).click();
		await expect( main.getByText( 'Product published.' ) ).toBeVisible();

		// A buyer searches the catalog, narrows it to the category and the fabric, and finds the product.
		const buyerContext = await browser.newContext( {
			storageState: { cookies: [], origins: [] },
		} );
		const buyer = await buyerContext.newPage();
		await buyer.goto( '/catalog/' );
		await buyer.getByLabel( 'Search products' ).fill( String( run ) );
		await buyer.getByRole( 'button', { name: 'Search' } ).click();
		await expect(
			buyer.getByRole( 'link', { name: productName } )
		).toBeVisible();
		await buyer
			.getByRole( 'link', { name: `${ categoryName } (1)` } )
			.click();
		await expect(
			buyer.getByRole( 'heading', { name: attributeName } )
		).toBeVisible();
		await buyer.getByRole( 'link', { name: `${ valueName } (1)` } ).click();
		await expect(
			buyer.getByRole( 'link', { name: `${ valueName } (1)` } )
		).toHaveAttribute( 'aria-current', 'true' );
		await expect(
			buyer.getByText( `Sold by ${ storeName }` )
		).toBeVisible();
		await buyer.getByRole( 'link', { name: productName } ).click();
		await expect(
			buyer.getByRole( 'heading', { name: productName, level: 1 } )
		).toBeVisible();

		expect( adminViolations ).toEqual( [] );
		expect( vendorViolations ).toEqual( [] );
		await vendorContext.close();
		await buyerContext.close();
	} );
} );
