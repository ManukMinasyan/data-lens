window.filamentChartJsPlugins ??= []

const DataLensAxisFormattingPlugin = {
    id: 'dataLensAxisFormatting',

    beforeInit(chart) {
        this.applyFormatting(chart)
    },

    applyFormatting(chart) {
        const yAxisConfig = chart.options?.scales?.y?.ticks?.callback

        if (!yAxisConfig || typeof yAxisConfig !== 'object' || !yAxisConfig.type) {
            return
        }

        const formatter = this.createFormatter(yAxisConfig)

        if (!formatter) {
            return
        }

        // Apply to Y-axis ticks
        chart.options.scales.y.ticks.callback = formatter

        // Apply same formatting to tooltips
        chart.options.plugins ??= {}
        chart.options.plugins.tooltip ??= {}
        chart.options.plugins.tooltip.callbacks ??= {}

        chart.options.plugins.tooltip.callbacks.label = (context) => {
            const label = context.dataset.label || ''
            const value = context.parsed.y ?? context.raw
            const formattedValue = formatter(value)
            return label ? `${label}: ${formattedValue}` : formattedValue
        }
    },

    createFormatter(config) {
        const { type, currency, decimals } = config

        switch (type) {
            case 'number':
                return (value) => this.formatNumber(value, decimals ?? 0)

            case 'number_thousands':
                return (value) => this.formatNumberThousands(value, decimals ?? 0)

            case 'number_millions':
                return (value) => this.formatNumberMillions(value, decimals ?? 1)

            case 'money_full':
                return (value) => this.formatMoneyFull(value, currency ?? '$', decimals ?? 2)

            case 'money_thousands':
                return (value) => this.formatMoneyThousands(value, currency ?? '$')

            case 'money_millions':
                return (value) => this.formatMoneyMillions(value, currency ?? '$', decimals ?? 1)

            case 'percentage':
                return (value) => this.formatPercentage(value, decimals ?? 1)

            default:
                return null
        }
    },

    formatNumber(value, decimals) {
        return value.toLocaleString(undefined, {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals
        })
    },

    formatNumberThousands(value, decimals) {
        if (Math.abs(value) >= 1000) {
            return (value / 1000).toLocaleString(undefined, {
                minimumFractionDigits: decimals,
                maximumFractionDigits: decimals
            }) + 'k'
        }
        return value.toLocaleString(undefined, {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals
        })
    },

    formatNumberMillions(value, decimals) {
        if (Math.abs(value) >= 1000000) {
            return (value / 1000000).toLocaleString(undefined, {
                minimumFractionDigits: decimals,
                maximumFractionDigits: decimals
            }) + 'M'
        }
        if (Math.abs(value) >= 1000) {
            return (value / 1000).toLocaleString(undefined, {
                maximumFractionDigits: 0
            }) + 'k'
        }
        return value.toLocaleString(undefined, {
            maximumFractionDigits: 0
        })
    },

    formatMoneyFull(value, currency, decimals) {
        return currency + value.toLocaleString(undefined, {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals
        })
    },

    formatMoneyThousands(value, currency) {
        if (Math.abs(value) >= 1000) {
            return currency + (value / 1000).toLocaleString(undefined, {
                maximumFractionDigits: 0
            }) + 'k'
        }
        return currency + value.toLocaleString(undefined, {
            maximumFractionDigits: 0
        })
    },

    formatMoneyMillions(value, currency, decimals) {
        if (Math.abs(value) >= 1000000) {
            return currency + (value / 1000000).toLocaleString(undefined, {
                minimumFractionDigits: decimals,
                maximumFractionDigits: decimals
            }) + 'M'
        }
        if (Math.abs(value) >= 1000) {
            return currency + (value / 1000).toLocaleString(undefined, {
                maximumFractionDigits: 0
            }) + 'k'
        }
        return currency + value.toLocaleString(undefined, {
            maximumFractionDigits: 0
        })
    },

    formatPercentage(value, decimals) {
        return value.toLocaleString(undefined, {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals
        }) + '%'
    }
}

window.filamentChartJsPlugins.push(DataLensAxisFormattingPlugin)
