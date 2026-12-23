module.exports = {
    plugins: {
        '@tailwindcss/postcss': {},
        "postcss-prefix-selector": {
            prefix: '.custom-fields-component',
            exclude: ['.data-lens-widget'],
        },
        ...(process.env.NODE_ENV === 'production' ? { cssnano: {} } : {}),
    },
}
