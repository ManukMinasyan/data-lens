export default defineAppConfig({
    github: {
        // The docs site lives in docs/, so "Edit this page" links need the
        // repository sub-directory or they resolve to a non-existent path.
        rootDir: 'docs',
    },
    docus: {
        title: 'Data Lens',
        description: 'Custom reporting for Laravel Filament — build dynamic reports, calculated fields, and exports.',
        header: {
            logo: {
                alt: 'Data Lens Logo',
            }
        }
    },
    seo: {
        title: 'Data Lens',
        description: 'Custom reporting for Laravel Filament — build dynamic reports, calculated fields, and exports.',
    },
    ui: {
        colors: {
            primary: 'blue',
            neutral: 'zinc'
        }
    },
    uiPro: {
        pageHero: {
            slots: {
                container: 'flex flex-col lg:grid py-16 sm:py-20 lg:py-24 gap-16 sm:gap-y-2'
            }
        }
    },
    toc: {
        title: 'On this page'
    }
})
