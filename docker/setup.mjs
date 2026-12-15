import {randomBytes} from 'node:crypto';
import {mkdir,readFile,writeFile} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';
import path from 'node:path';
import {parseEnv} from 'node:util';

const args=process.argv.slice(2);
const flag=name=>{const i=args.indexOf(name);return i<0?null:args[i+1];};
if(args.includes('--help')){
  console.log('node docker/setup.mjs [--env development|test|production] [--domain example.org --new-installation | --qr-key-file /private/qr-key]');
  process.exit(0);
}
const root=fileURLToPath(new URL('../',import.meta.url));
const envPath=path.join(root,'.env');
let original='';
try{original=await readFile(envPath,'utf8');}catch(error){if(error.code!=='ENOENT')throw error;}
const template=parseEnv(await readFile(path.join(root,'.env.example'),'utf8'));
const saved=parseEnv(original);
const mode=flag('--env')||(saved.APP_ENV==='production'?'production':'development');
if(!['development','test','production'].includes(mode))throw new Error('Invalid --env.');
if(original&&mode!=='test'&&saved.APP_ENV!==mode)throw new Error('Use a separate checkout for each environment; preserve the existing root .env.');
const config={...template,...saved};
const prod=mode==='production';
if(!original){
  config.APP_ENV=prod?'production':'development';
  config.DB_NAME=prod?'sigae_prod':config.DB_NAME;
  config.DB_HOST=prod?'db':'127.0.0.1';
  config.DB_PORT=prod?'3306':config.SIGAE_DB_PORT;
  config.SESSION_SECURE=prod?'true':'false';
  config.SIGAE_PRIVATE_DIR=prod?'./docker/private/production':config.SIGAE_PRIVATE_DIR;
}
if(prod){
  config.SIGAE_DOMAIN=flag('--domain')||config.SIGAE_DOMAIN;
  if(!/^(?=.{1,253}$)[a-zA-Z0-9]+(?:[.-][a-zA-Z0-9]+)*\.[a-zA-Z]{2,}$/.test(config.SIGAE_DOMAIN))throw new Error('Production requires a valid domain in the root .env or CLI flags.');
  config.APP_URL=`https://${config.SIGAE_DOMAIN}`;
  if(config.SESSION_SECURE!=='true')throw new Error('Production requires SESSION_SECURE=true.');
}
if(!config.QR_TOKEN_KEY&&flag('--qr-key-file'))config.QR_TOKEN_KEY=(await readFile(path.resolve(flag('--qr-key-file')),'utf8')).trim();
if(prod&&!config.QR_TOKEN_KEY&&!args.includes('--new-installation'))throw new Error('Preserve the QR key with --qr-key-file, or use --new-installation for an empty installation.');
for(const key of ['DB_PASS','QR_TOKEN_KEY','SIGAE_ROOT_PASSWORD','SIGAE_BACKUP_PASSWORD','SIGAE_TEST_DB_PASS','SIGAE_TEST_ROOT_PASSWORD','SIGAE_TEST_BACKUP_PASSWORD','SIGAE_TEST_QR_TOKEN_KEY']){
  if(!config[key])config[key]=randomBytes(32).toString('hex');
  if(!/^[a-f0-9]{64}$/.test(config[key]))throw new Error(`Invalid ${key}: Docker requires the preserved or generated 64-character hexadecimal value.`);
}
if(!/^sigae_[a-z0-9_]+$/.test(config.DB_NAME)||!/^sigae_[a-z0-9_]+$/.test(config.DB_USER))throw new Error('Invalid DB_NAME or DB_USER.');
const targets=[];
for(const [directory,values] of [
  [config.SIGAE_PRIVATE_DIR,{db_password:config.DB_PASS,root_password:config.SIGAE_ROOT_PASSWORD,backup_password:config.SIGAE_BACKUP_PASSWORD}],
  [config.SIGAE_TEST_PRIVATE_DIR,{db_password:config.SIGAE_TEST_DB_PASS,root_password:config.SIGAE_TEST_ROOT_PASSWORD,backup_password:config.SIGAE_TEST_BACKUP_PASSWORD}],
]){
  const resolved=path.resolve(root,directory);
  if(!resolved.startsWith(path.join(root,'docker','private')+path.sep))throw new Error('Secret artifacts must stay under docker/private/.');
  for(const [name,value] of Object.entries(values)){
    const file=path.join(resolved,name);
    try{if((await readFile(file,'utf8')).trim()!==value)throw new Error('A SQL secret differs from the root .env. Rotate the database credentials explicitly; existing volumes were preserved.');}
    catch(error){if(error.code!=='ENOENT')throw error;}
    targets.push({file,value,directory:resolved});
  }
}
// Conservar los comentarios y valores existentes. Nunca mostrar las claves privadas.
const encode=value=>{
  if(/[\r\n']/.test(value))throw new Error('Multiline or single-quoted values are not supported by the setup writer.');
  return /^[a-zA-Z0-9_./:@+-]*$/.test(value)?value:`'${value}'`;
};
let content=original;
if(content&&!content.endsWith('\n'))content+='\n';
for(const [key,value] of Object.entries(config)){
  if(Object.hasOwn(saved,key)&&saved[key]!=='' ){
    if(saved[key]!==value)throw new Error(`Edit ${key} directly in the root .env before preparing Docker.`);
  }else if(Object.hasOwn(saved,key)&&saved[key]!==value){
    content=content.replace(new RegExp(`^${key}=.*$`,'m'),`${key}=${encode(value)}`);
  }else if(!Object.hasOwn(saved,key))content+=`${key}=${encode(value)}\n`;
}
if(content!==original)await writeFile(envPath,content,{mode:0o600});
for(const target of targets){
  await mkdir(target.directory,{recursive:true,mode:0o700});
  await writeFile(target.file,target.value,{mode:0o600});
}
if(prod&&config.CLOUDFLARE_TUNNEL_TOKEN){
  if(!/^[A-Za-z0-9_+\/=-]+$/.test(config.CLOUDFLARE_TUNNEL_TOKEN))throw new Error('Invalid Cloudflare Tunnel token.');
  await writeFile(path.join(path.resolve(root,config.SIGAE_PRIVATE_DIR),'tunnel_token'),config.CLOUDFLARE_TUNNEL_TOKEN,{mode:0o600});
}
console.log('Root .env prepared; SQL secret artifacts synchronized. Existing credentials and QR keys were preserved.');
