// @ts-check
const { defineConfig } = require('@playwright/test');

module.exports = defineConfig({
	testDir: '.',
	timeout: 60000,
	workers: 1,
	use: {
		baseURL: process.env.LVMU_BASE_URL || 'http://localhost:8099',
	},
});
