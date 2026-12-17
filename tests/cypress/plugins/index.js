const { execFileSync } = require('child_process');
const { createHmac } = require('crypto');

module.exports = (on, config) => {
  on('task', {
    signKomojuWebhook({ body, secret }) {
      return createHmac('sha256', secret).update(body, 'utf8').digest('hex');
    },
    wordpressFixture(input) {
      const container = config.env.WORDPRESS_CONTAINER;
      if (!container) {
        throw new Error('Set CYPRESS_WORDPRESS_CONTAINER to a dedicated WordPress test container.');
      }

      const result = execFileSync('docker', [
        'exec', '-i', container, 'php',
        '/var/www/html/wp-content/plugins/komoju-woocommerce/tests/cypress/support/webhook-fixtures.php',
      ], {
        input: JSON.stringify({ ...input, baseUrl: config.baseUrl }),
        encoding: 'utf8',
        timeout: 15000,
      });
      return JSON.parse(result);
    },
  });
  return config;
};
