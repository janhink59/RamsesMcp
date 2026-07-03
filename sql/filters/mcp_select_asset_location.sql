execute dropni 'mcp_select_asset_location'
GO
create procedure mcp_select_asset_location
	@free_text varchar(8000)='',
	@top_n int=0
as

if isnull(@top_n,0)<1 set @top_n=1000

set @free_text=coalesce(dbo.f_php_trim_html(@free_text),'')

select f.*
	,dbo.f_fuzzy_match(@free_text,f.name)
	+dbo.f_fuzzy_match(@free_text,f.physical_name)
	+dbo.f_fuzzy_match(@free_text,f.room_name)
	+dbo.f_fuzzy_match(@free_text,f.building_name)
	+dbo.f_fuzzy_match(@free_text,f.site_name) rank
into #ttt
from f_crr_asset_location() f

select top(@top_n)
	*
from #ttt
where rank>0 or @free_text=''
order by rank desc
	,org_name
	,site_name
	,building_name
	,room_name
	,physical_name
	,name

--order by name
GO
--execute mcp_select_asset_location 'internet',0
--select dbo.f_fuzzy_match('Táborská',' moje budova')
GO
