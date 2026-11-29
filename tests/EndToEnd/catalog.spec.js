/**
 * A vendor's product, end to end (core.catalog §8, TEST-1 Layer 7).
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { watchPolicy } = require( './csp' );

/**
 * A small PNG, as a file input takes it.
 *
 * @return {{name: string, mimeType: string, buffer: Buffer}} The file.
 */
function png() {
	return {
		name: 'shirt.png',
		mimeType: 'image/png',
		buffer: Buffer.from(
			'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAFklEQVR4nGM4UaFBEmIY1TCqYfhqAAADaGgQ43GRdgAAAABJRU5ErkJggg==',
			'base64'
		),
	};
}

test.describe( 'Products', () => {
	test( 'a vendor publishes a variable product with an image; it sells on its store page and WooCommerce page, "Sold by" its store, until the vendor is suspended', async ( {
		browser,
		requestUtils,
	} ) => {
		const run = Date.now();
		const storeName = `Linen House ${ run }`;
		const productName = `Linen shirt ${ run }`;
		const vendorContext = await browser.newContext( {
			storageState: { cookies: [], origins: [] },
		} );
		const vendor = await vendorContext.newPage();
		const violations = watchPolicy( vendor );
		const main = vendor.getByRole( 'main' );
		const menu = vendor.getByRole( 'navigation', { name: 'Dashboard' } );

		// A visitor applies and is approved, and opens their store.
		await vendor.goto( '/dashboard/' );
		await vendor.getByLabel( 'Email' ).fill( `linen-${ run }@example.com` );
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
		const storeUrl = await main
			.getByRole( 'link', { name: /View your store/ } )
			.getAttribute( 'href' );

		// They create a variable product in two sizes, with an image, and publish it.
		await menu
			.getByRole( 'link', { name: 'Products', exact: true } )
			.click();
		await main.getByRole( 'link', { name: 'Add product' } ).click();
		await main.getByLabel( 'Product type' ).selectOption( 'variable' );
		await main.getByLabel( 'Name', { exact: true } ).fill( productName );
		await main.getByRole( 'button', { name: 'Add attribute' } ).click();
		await main.getByLabel( 'Attribute', { exact: true } ).fill( 'Size' );
		const values = main.getByLabel( 'Values', { exact: true } );
		await values.fill( 'S' );
		await values.press( 'Enter' );
		await values.fill( 'M' );
		await values.press( 'Enter' );
		await main
			.getByRole( 'button', { name: 'Add every combination' } )
			.click();
		await main.getByLabel( 'Price of S', { exact: true } ).fill( '30' );
		await main.getByLabel( 'Price of M', { exact: true } ).fill( '32' );
		await main.getByRole( 'button', { name: 'Add images' } ).click();
		const picker = vendor.getByRole( 'dialog' );
		await picker.locator( 'input[type="file"]' ).setInputFiles( png() );
		await expect( picker.getByText( 'Uploaded' ) ).toBeVisible();
		await picker.getByRole( 'button', { name: 'Add 1 image' } ).click();
		await main.getByRole( 'button', { name: 'Create draft' } ).click();
		await main.getByRole( 'button', { name: 'Publish' } ).click();
		await expect( main.getByText( 'Product published.' ) ).toBeVisible();

		// Visitors find it on the store page, and on its own page "Sold by" the store; it goes into the cart.
		const visitorContext = await browser.newContext( {
			storageState: { cookies: [], origins: [] },
		} );
		const visitor = await visitorContext.newPage();
		await visitor.goto( storeUrl );
		await visitor.getByRole( 'link', { name: productName } ).click();
		await expect(
			visitor.getByRole( 'heading', { name: productName, level: 1 } )
		).toBeVisible();
		await expect(
			visitor.getByText( `Sold by ${ storeName }` )
		).toBeVisible();
		const productUrl = visitor.url();
		await visitor.getByLabel( 'Size' ).selectOption( 'M' );
		await visitor
			.getByRole( 'button', { name: 'Add to cart', exact: true } )
			.click();
		await visitor.goto( '/cart/' );
		await expect( visitor.getByText( productName ).first() ).toBeVisible();

		// Suspending the vendor stops the sale at once (CTL-13)...
		const store = await requestUtils.rest( {
			path: `/mercatus/v1/stores/${ storeUrl
				.split( '/' )
				.filter( Boolean )
				.pop() }`,
			params: { context: 'edit' },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: `/mercatus/v1/vendors/${ store.vendor_id }/suspend`,
			data: { reason: 'Testing suspension' },
		} );
		await visitor.goto( productUrl );
		await visitor.getByLabel( 'Size' ).selectOption( 'S' );
		await visitor
			.getByRole( 'button', { name: 'Add to cart', exact: true } )
			.click();
		// WooCommerce words it differently by version; either way, nothing of the store's stays in the cart.
		const cart = await (
			await visitor.request.get( '/wp-json/wc/store/v1/cart' )
		).json();
		expect( cart.items ).toEqual( [] );
		expect( ( await visitor.goto( storeUrl ) ).status() ).toBe( 404 );

		// ...and once the bulk lane has run, the product's page is hidden too. The site's WP-Cron doesn't run
		// by itself here, so the spec runs it.
		await expect
			.poll(
				async () => {
					await visitor.request.get( '/wp-cron.php' );

					return ( await visitor.request.get( productUrl ) ).status();
				},
				{ timeout: 60000, intervals: [ 2000 ] }
			)
			.toBe( 404 );

		expect( violations ).toEqual( [] );
		await vendorContext.close();
		await visitorContext.close();
	} );
} );
