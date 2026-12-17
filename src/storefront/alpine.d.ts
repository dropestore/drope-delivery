// O alpinejs não traz tipos; o suficiente para o build e o editor.
declare module 'alpinejs' {
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const Alpine: any;
    export default Alpine;
}
