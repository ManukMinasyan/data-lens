// https://nuxt.com/docs/api/configuration/nuxt-config
const baseURL = process.env.NUXT_APP_BASE_URL || '/'
const docsVersion = process.env.DOCS_VERSION || '4.x'

export default defineNuxtConfig({
    extends: 'docus',
    modules: ['@nuxt/image', '@nuxt/scripts'],
    devtools: { enabled: true },
    site: {
        name: 'Data Lens',
    },
    // Served under /data-lens/ on GitHub Pages: a robots.txt there would be ignored, and
    // @nuxt/robots refuses to generate one under a base URL.
    robots: {
        robotsTxt: false,
    },
    runtimeConfig: {
        public: {
            docsVersion,
        },
    },
    appConfig: {
        docus: {
            url: `https://padmission.github.io${baseURL}`,
            image: `${baseURL}og-image.png`,
            header: {
                logo: {
                    light: `${baseURL}logo-light.svg`,
                    dark: `${baseURL}logo-dark.svg`,
                },
            },
        },
        seo: {
            ogImage: `${baseURL}og-image.png`,
        },
    },
    app: {
        baseURL,
        buildAssetsDir: 'assets',
        head: {
            link: [
                {
                    rel: 'icon',
                    type: 'image/svg+xml',
                    href: baseURL + 'favicon.svg',
                },
            ],
        },
    },
    image: {
        provider: 'none',
    },
    content: {
        build: {
            markdown: {
                highlight: {
                    langs: ['php', 'blade', 'bash', 'json', 'css'],
                },
            },
        },
    },
    llms: {
        domain: `https://padmission.github.io${baseURL.replace(/\/$/, '')}`,
    },
    nitro: {
        preset: 'github_pages',
    },
})
