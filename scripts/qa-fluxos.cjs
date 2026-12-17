// Run against an isolated local fixture with admin@example.test and owner@example.test only.
const { chromium } = require('playwright');
const base = new URL(process.env.QA_BASE);
if (!['127.0.0.1','localhost'].includes(base.hostname)) throw Error('Local fixture required');

(async () => {
    const browser = await chromium.launch({ channel: 'chrome', headless: false });
    const errors = [];
    const run = Date.now();
    try {
        for (const role of ['owner','admin']) {
            const page = await browser.newPage();
            page.setDefaultTimeout(8000);
            page.on('pageerror', error => errors.push(error.message));
            page.on('response', r => {
                if (r.url().startsWith(base.origin) && r.status() >= 400) errors.push(r.status()+' '+r.url());
            });
            await page.goto(base.origin+'/login');
            await page.fill('[name=email]', role+'@example.test');
            await page.fill('[name=password]', 'password');
            await page.press('[name=password]', 'Enter');
            await page.waitForURL(u => u.pathname !== '/login');
            const paths = role === 'owner'
                ? ['/', '/empresa','/produtos','/chat','/leads','/prospeccao','/piloto','/calendario','/operacoes','/plataforma','/simulador','/profile','/loja/demo']
                : ['/admin/operacoes','/admin/agentes','/admin/empresas','/admin/empresas/nova','/admin/empresas/1/plataforma','/admin/dominios','/admin/custos'];
            for (const locale of ['es','pt_BR']) {
                await page.goto(base.origin+'/lang/'+locale, {referer: base.origin+paths[0]});
                for (const path of paths) {
                    const response = await page.goto(base.origin+path);
                    if (!response.ok()) throw Error(path+' '+response.status());
                    for (const width of [1440,1366,768,390,375,320]) {
                        await page.setViewportSize({ width, height: 812 });
                        await page.waitForTimeout(120);
                        if (await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)) errors.push(path+' overflow '+width);
                    }
                }
                console.log(role,locale,paths.length,'rotas',errors);
            }
            if (role === 'owner') {
                await page.goto(base.origin+'/leads');
                await page.setViewportSize({width:1366,height:812});
                const columns = page.locator('#leads-table details').filter({hasText:'Colunas visíveis'});
                await columns.locator('summary').click();
                await columns.locator('input').first().uncheck();
                await page.waitForFunction(() => document.querySelector('#leads-table th:nth-child(2)').offsetWidth === 0);
                await page.reload();
                await page.locator('#leads-table th:nth-child(2)').waitFor({state:'hidden'});
                await columns.locator('summary').click();
                await columns.locator('input').first().check();
                await page.locator('#leads-table th:nth-child(2)').waitFor({state:'visible'});
                await page.setViewportSize({width:320,height:812});
                const name = 'Demo '+run;
                const number = '4799'+String(run).slice(-7);
                for (let index=0; index<2; index++) {
                    await page.locator('[wire\\:click="abrirAddModal"]').click();
                    await page.fill('#add-nome',name);
                    await page.fill('#add-telefone',number);
                    await page.locator('#add-nome').focus();
                    if (index) await page.getByText('Abrir cadastro',{exact:true}).waitFor();
                    const shared = page.locator('input[wire\\:model="sharedPhone"]');
                    if (await shared.isVisible()) await shared.check();
                    await page.locator('form[wire\\:submit="salvarLead"] button[type=submit]').click();
                    if (index) await page.getByText('Este contato já existe.').waitFor();
                    else await page.locator('#add-nome').waitFor({state:'hidden'});
                }
            } else {
                for (const tab of ['projeto','dados','agentes','workflows','integracoes','templates','conhecimento','membros','operacoes']) {
                    await page.goto(base.origin+'/admin/empresas/1/plataforma?tab='+tab);
                    await page.locator('nav details[open] a[aria-current=page]').waitFor();
                    if (await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)) errors.push(tab+' overflow 320');
                }
                await page.goto(base.origin+'/admin/empresas/nova');
                await page.fill('#quick-empresa-nome','Empresa '+run);
                await page.fill('#quick-owner-name','Responsável QA');
                await page.fill('#quick-owner-email','owner'+run+'@example.test');
                await page.fill('#quick-owner-password','SenhaSegura98765');
                await page.locator('form[wire\\:submit="createTenant"] button[type=submit]').click();
                await page.getByText('Projeto criado em rascunho',{exact:true}).waitFor();
                await page.getByText('Abrir projeto e homologar',{exact:true}).click();
                await page.getByRole('button',{name:'Iniciar revisão',exact:true}).click();
                await page.locator('li[aria-current=step]').filter({hasText:'Revisão'}).waitFor();
                await page.getByText('Pacote do projeto',{exact:true}).click();
                const [file] = await Promise.all([
                    page.waitForEvent('download'),
                    page.getByRole('button',{name:'Baixar pacote JSON'}).click()
                ]);
                JSON.parse(require('fs').readFileSync(await file.path(), 'utf8'));
                await file.delete();
                const tenant = new URL(page.url()).pathname.match(/empresas\/(\d+)\/plataforma/)[1];
                await page.goto(base.origin+'/admin/operacoes');
                const switchForm = page.locator('form[data-confirm-action]:has(input[name="empresa_id"][value="'+tenant+'"]):has(input[name="action"])');
                for (const [action,next] of [['Pausar','Retomar'],['Retomar','Pausar']]) {
                    await switchForm.getByRole('button',{name:action,exact:true}).click();
                    await page.getByRole('alertdialog').getByRole('button',{name:action,exact:true}).click();
                    await switchForm.getByRole('button',{name:next,exact:true}).waitFor();
                }
            }
            console.log(role,'OK');
        }
        if (errors.length) throw Error(errors.join('\n'));
    } finally {
        await browser.close();
    }
})();
