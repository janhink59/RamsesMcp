<?php
declare(strict_types=1);

class xlsx_mcp_tools extends xlsx_abstract {

	function prepare()
	{
		$this->setDataType("name,title,description", "varchar", "mcp_tool")
			->setDataType("is_generic,more_results", "bit")

			->setDataType("name,param_name,param_title,param_type,description", "varchar", "mcp_tool_param")
			->setDataType("sort_order", "int")                              // Číselné pořadí parametrů v UI a JSON Schema
			->setDataType("is_required", "bit")

			->setDataType("scenario_code,title,intent,keywords,when_to_use,when_not_to_use,instructions", "varchar", "mcp_scenario")

			->setDataType("report_code,title,procedure_name,description,select_columns,order_by", "varchar", "mcp_report")
			->setDataType("is_generic,more_results", "bit")

			->setDataType("report_code,param_name,param_title,param_type,description", "varchar", "mcp_report_param")
			->setDataType("is_array,is_required", "bit")                    // Logické příznaky pole a povinnosti parametru reportu

			->setDataType("select_code,title,description,keywords,free_text_description,procedure_name,select_columns,order_by", "varchar", "mcp_select") // Textová metadata výběrů včetně title a keywords
			->setDataType("use_free_text", "bit")                           // Příznak podpory fulltextového vyhledávání

			->setDataType("report_code,name,header", "varchar", "mcp_report_columns");
	}
}
