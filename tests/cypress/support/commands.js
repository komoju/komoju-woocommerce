/// <reference types="cypress" />

// ***********************************************
// This example commands.js shows you how to
// create various custom commands and overwrite
// existing commands.
//
// For more comprehensive examples of custom
// commands please read more here:
// https://on.cypress.io/custom-commands
// ***********************************************
//
//
// -- This is a parent command --
// Cypress.Commands.add('login', (email, password) => { ... })
//
//
// -- This is a child command --
// Cypress.Commands.add('drag', { prevSubject: 'element'}, (subject, options) => { ... })
//
//
// -- This is a dual command --
// Cypress.Commands.add('dismiss', { prevSubject: 'optional'}, (subject, options) => { ... })
//
//
// -- This will overwrite an existing command --
// Cypress.Commands.overwrite('visit', (originalFn, url, options) => { ... })

Cypress.Commands.add('installWordpress', () => {
  cy.visit('/wp-admin');

  cy.window().then(win => {
    if (!win.document.querySelector('#setup')) {
      cy.log('Wordpress already installed');
      return;
    }
    cy.log('Wordpress not yet installed. Installing now.');

    cy.contains('English (United States)').click();
    cy.get('#language-continue').click();

    cy.get('#weblog_title').clear().type('Degica Mart');
    cy.get('#user_login').clear().type('degica');
    cy.get('#pass1').clear().type('deg1kaX7reme!');
    cy.get('#admin_email').clear().type('dev@degica.com');
    cy.get('#submit').click();
  });
});

Cypress.Commands.add('signinToWordpress', () => {
  cy.visit('/wp-admin');
  cy.wait(1000);

  cy.get('body').then(($body) => {
    if (!$body.find('#loginform').length) {
      cy.log('Already logged in');
      return;
    }
    cy.log('Logging in');
    cy.get('#user_login').should('be.visible').clear().type('degica');
    cy.get('#user_pass').should('be.visible').clear().type('deg1kaX7reme!');
    cy.get('#wp-submit').should('be.visible').click();
  });
  cy.wait(1000);
});

Cypress.Commands.add('installWooCommerce', () => {
  cy.visit('/wp-admin/plugins.php');

  cy.window().then(win => {
    if (!win.document.querySelector('tr[data-slug="woocommerce"].inactive')) {
      cy.log('WooCommerce already activated');
      return;
    }

    cy.get('tr[data-slug="woocommerce"]').contains('Activate').click();
    cy.wait(1000);

    cy.visit('/wp-admin/edit.php?post_type=product&page=product_importer');
    cy.get('#upload').selectFile({
      contents: Cypress.Buffer.from('ID,Type,SKU,Name,Published,"Is featured?","Visibility in catalog","Short description",Description,"Date sale price starts","Date sale price ends","Tax status","Tax class","In stock?",Stock,"Low stock amount","Backorders allowed?","Sold individually?","Weight (kg)","Length (cm)","Width (cm)","Height (cm)","Allow customer reviews?","Purchase note","Sale price","Regular price",Categories,Tags,"Shipping class",Images,"Download limit","Download expiry days",Parent,"Grouped products",Upsells,Cross-sells,"External URL","Button text",Position\n10,simple,komoju-sticker,"KOMOJU Sticker",1,0,visible,,"The best sticker around",,,taxable,,1,,,0,0,,,,,1,,,12,Uncategorized,,,,,,,,,,,,0'
      ),
      fileName: 'example-product.csv',
      mimeType: 'text/csv'
    });
    cy.contains('Continue').click();
    cy.contains('Run the importer').click();
    cy.contains('Import complete! 1 product imported').should('exist');
  });
});

Cypress.Commands.add('installKomoju', () => {
  cy.visit('/wp-admin/plugins.php');

  cy.window().then(win => {
    if (!win.document.querySelector('tr[data-slug="komoju-japanese-payments"].inactive')) {
      cy.log('KOMOJU already activated');
      return;
    }

    cy.get('tr[data-slug="komoju-japanese-payments"]').contains('Activate').click();
  });
});

Cypress.Commands.add('postKomojuWebhook', (body, options = {}) => {
  const rawBody = typeof body === 'string' ? body : JSON.stringify(body);
  const secret = options.secret === undefined ? 'test_webhook_secret' : options.secret;
  const signature = options.signature === undefined
    ? cy.task('signKomojuWebhook', { body: rawBody, secret }, { log: false })
    : cy.wrap(options.signature, { log: false });

  return signature.then(value => {
    const headers = {
      'Content-Type': 'application/json',
      'X-Komoju-Event': JSON.parse(rawBody).type,
      'User-Agent': 'Komoju-Webhook',
    };
    if (value !== null) headers['X-Komoju-Signature'] = value;

    return cy.request({
      method: 'POST',
      url: '/?wc-api=WC_Gateway_Komoju',
      headers,
      body: rawBody,
      failOnStatusCode: false,
      log: false,
    });
  });
});

Cypress.Commands.add('configureKomojuWebhooks', () => {
  return cy.task('wordpressFixture', {
    action: 'setOptions',
    options: {
      komoju_woocommerce_webhook_secret: 'test_webhook_secret',
      komoju_woocommerce_invoice_prefix: 'WC-',
      komoju_woocommerce_ipn_async: 'no',
    },
  }, { log: false });
});

// Persist credentials via the quick-setup POST rather than the settings form:
// the write-only key fields don't reliably mark the form dirty, so the form's
// "Save changes" button may stay disabled. The POST writes the options directly
// (the real connect flow's path). A fresh nonce is rendered on each page load.
Cypress.Commands.add('saveKomojuCredentials', (
  secretKey = Cypress.env('KOMOJU_SECRET_KEY'),
  publishableKey = Cypress.env('KOMOJU_PUBLISHABLE_KEY')
) => {
  if (!secretKey) {
    throw new Error('Cypress.env("KOMOJU_SECRET_KEY") is empty. Provide a valid sk_test_... key.');
  }
  if (!publishableKey) {
    throw new Error('Cypress.env("KOMOJU_PUBLISHABLE_KEY") is empty. Provide a valid pk_test_... key.');
  }

  cy.visit('/wp-admin/admin.php?page=wc-settings&tab=komoju_settings');
  cy.get('a.komoju-setup').invoke('attr', 'href').then((href) => {
    const nonce = new URL(href, Cypress.config('baseUrl')).searchParams.get('nonce');
    cy.request({
      method: 'POST',
      url: '/?wc-api=WC_Gateway_Komoju',
      form: true,
      log: false,
      body: {
        secret_key: secretKey,
        publishable_key: publishableKey,
        webhook_secret: 'test_webhook_secret',
        merchant_name: 'Cypress Test Merchant',
        nonce,
      },
    }).its('status').should('eq', 200);
  });
});

Cypress.Commands.add('setupKomoju', (
  paymentTypes = [],
  secretKey = Cypress.env('KOMOJU_SECRET_KEY'),
  publishableKey = Cypress.env('KOMOJU_PUBLISHABLE_KEY')
) => {
  cy.saveKomojuCredentials(secretKey, publishableKey);

  // The endpoint field's "Edit" button only appears while the value is default.
  cy.visit('/wp-admin/admin.php?page=wc-settings&tab=komoju_settings&section=api_settings');
  cy.get('.komoju-endpoint-komoju_woocommerce_fields_url').then($element => {
    const $edit = $element.find('.komoju-endpoint-edit');
    if ($edit.length > 0) { return cy.wrap($edit).click(); }
  });
  cy.get('#komoju_woocommerce_fields_url').should('not.be.disabled').clear().type('https://multipay.staging.komoju-dev.com/fields.js');
  cy.contains('Save changes').should('not.be.disabled').click();

  cy.contains('Payment methods').click();

  // Checkboxes only render once the saved key lets the plugin reach the API.
  cy.get('.komoju-payment-methods input[type="checkbox"]', { timeout: 20000 }).should('exist');

  cy.get('.komoju-payment-methods input[type="checkbox"]').each($match => {
    if ($match.prop('checked')) cy.wrap($match).uncheck();
  });

  paymentTypes.forEach(slug => {
    cy.get('.komoju-payment-methods').then($list => {
      if ($list.find(`input[type="checkbox"][value="${slug}"]`).length) {
        cy.get(`.komoju-payment-methods input[type="checkbox"][value="${slug}"]`)
          .check()
          .then(() => {
            cy.log(`KOMOJU payment method checkbox for "${slug}" found and checked.`);
          });
      } else {
        cy.log(`KOMOJU payment method checkbox for "${slug}" not found.`);
      }
    });
  });

  cy.contains('Save changes').should('not.be.disabled').click();
});

Cypress.Commands.add('enablePaymentGateway', (slug) => {
  cy.get(`tr[data-gateway_id="${slug}"]`)
    .find('.woocommerce-input-toggle')
    .each($match => {
      if ($match[0].textContent === 'No') cy.wrap($match).click();
    });
});

Cypress.Commands.add('goToStore', () => {
  cy.visit('/?page_id=6');
});

Cypress.Commands.add('fillInAddress', () => {
  cy.get('.wc-block-components-address-address-wrapper').then(($el) => {
    if ($el.hasClass('is-editing')) {
      cy.get('#billing-last_name').clear().type('Johnson');
      cy.get('#billing-first_name').clear().type('Test');
      cy.get('#billing-country').select('Japan');
      cy.get('#billing-state').select('Tokyo');
      cy.get('#billing-postcode').clear().type('180-0004');
      cy.get('#billing-city').clear().type('Musashino');
      cy.get('#billing-address_1').clear().type('address');
      cy.get('#billing-phone').clear().type('123123213213213');
    }
  });
});

Cypress.Commands.add('iframe', { prevSubject: 'element' }, ($iframe) => {
  // get the iframe > document > body
  // and retry until the body element is not empty
  Cypress.log({
    name: 'iframe',
    consoleProps() {
      return {
        iframe: $iframe,
      };
    },
  });

  return cy.wrap($iframe)
    .its('0.contentDocument.body').should('not.be.empty')
    // wraps "body" DOM element to allow
    // chaining more Cypress commands, like ".find(...)"
    // https://on.cypress.io/wrap
    .then(cy.wrap)
})

Cypress.Commands.add('createOrder', ({ gateway = '' } = {}) => {
  return cy.task('wordpressFixture', {
    action: 'createOrder',
    gateway,
  }, { log: false });
});

Cypress.Commands.add('addItemAndProceedToCheckout', () => {
  cy.get('body').then(($body) => {
    if ($body.find('button:contains("Add to cart")').length > 0) {
      cy.contains('button', 'Add to cart').click({ force: true });
    }
  });

  cy.get('.wc-block-mini-cart__button').should('be.visible').click({ force: true });
  cy.contains('Go to checkout').should('be.visible').click();
});

Cypress.Commands.add('clickPaymentTab', () => {
  cy.visit('/wp-admin/admin.php?page=wc-settings&tab=checkout');
});

Cypress.Commands.add('setCurrency', (currency) => {
  cy.visit('/wp-admin/admin.php?page=wc-settings')
  cy.get('#select2-woocommerce_currency-container').type(`${currency}{enter}`);
  cy.get('#select2-woocommerce_currency-container').invoke('val').then((val) => {
    if (val !== currency.toUpperCase()) {
      cy.contains('Save changes').then(($btn) => {
        if (!$btn.is(':disabled')) {
          cy.wrap($btn).click();
        }
      })
    }
  })
});